<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Services\Plataforma\Base64Url;
use App\Services\Plataforma\ChavesPlataforma;
use App\Services\Plataforma\TokenPlataforma;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\PlataformasNoLandlord;
use Tests\TestCase;

/**
 * Chaves das plataformas no landlord (ADR-0033 do portal): o GPE Docs gera e troca a própria, lê a
 * do GPE2 na linha dele e a do portal pelo JWKS; publica as suas em /.well-known/jwks.json e
 * responde ao ping — as duas rotas em qualquer host, sem município.
 *
 * Precisa de Postgres migrado — ver o comentário de ExcluirContaCidadaoTest (mesmos comandos), com
 * a conexão landlord no mesmo banco (LANDLORD_DB_*).
 */
class ChavesPlataformaTest extends TestCase
{
    use PlataformasNoLandlord;

    private const JWKS_DO_PORTAL = 'http://portal.teste/.well-known/jwks.json';

    private ChavesPlataforma $chaves;

    protected function setUp(): void
    {
        parent::setUp();
        if (config('database.connections.'.config('database.default').'.driver') !== 'pgsql') {
            $this->markTestSkipped('Precisa de Postgres migrado (ver ExcluirContaCidadaoTest).');
        }
        $this->criarPlataformas();
        TokenPlataforma::esquecer();
        $this->chaves = new ChavesPlataforma;
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        $this->apagarPlataformas();
        parent::tearDown();
    }

    private function linha(string $codigo): object
    {
        return DB::connection('landlord')->table('plataformas')->where('codigo', $codigo)->first();
    }

    // ── A própria ────────────────────────────────────────────────────────────────────────────

    public function test_gera_a_propria_na_primeira_vez_cifrada_com_o_app_key(): void
    {
        Carbon::setTestNow('2026-12-07 10:20:30');
        [$kid, $semente] = $this->chaves->propria();

        $linha = $this->linha('gpedocs');
        $this->assertSame('gpedocs-20261207102030', $kid);
        $this->assertSame($kid, $linha->kid);
        $this->assertSame(Base64Url::codificar($semente), Crypt::decryptString($linha->chave_privada), 'a semente fica cifrada');
        $this->assertStringNotContainsString(Base64Url::codificar($semente), $linha->chave_privada);
        $this->assertSame($linha->chave_publica, Base64Url::codificar(sodium_crypto_sign_publickey(sodium_crypto_sign_seed_keypair($semente))));
        $this->assertNotNull($linha->ultimo_uso_em);

        Carbon::setTestNow('2026-12-07 10:25:00');
        $this->assertSame([$kid, $semente], $this->chaves->propria(), 'com chave, não gera outra');
        $this->assertNull($this->linha('gpe2')->kid, 'ninguém gera chave para outro');
    }

    public function test_linha_que_ainda_nao_existe_e_criada(): void
    {
        DB::connection('landlord')->table('plataformas')->where('codigo', 'gpedocs')->delete();

        [$kid] = $this->chaves->propria();

        $this->assertSame($kid, $this->linha('gpedocs')->kid);
    }

    public function test_troca_pedida_gera_outra_e_a_anterior_vale_24_h(): void
    {
        Carbon::setTestNow('2026-12-07 10:00:00');
        [$kidAntigo] = $this->chaves->propria();
        $publicaAntiga = $this->linha('gpedocs')->chave_publica;
        $vencida = ['kid' => 'gpedocs-velha', 'publica' => self::PUBLICA, 'ate' => '2026-12-01T00:00:00+00:00'];
        $this->plataforma('gpedocs', ['trocar_solicitada_em' => now(), 'anteriores' => json_encode([$vencida])]);

        Carbon::setTestNow('2026-12-07 11:00:00');
        [$kidNovo] = $this->chaves->propria();

        $linha = $this->linha('gpedocs');
        $this->assertSame('gpedocs-20261207110000', $kidNovo);
        $this->assertNull($linha->trocar_solicitada_em);
        $anteriores = json_decode($linha->anteriores, true);
        $this->assertCount(1, $anteriores, 'a vencida sai na troca');
        $this->assertSame([$kidAntigo, $publicaAntiga], [$anteriores[0]['kid'], $anteriores[0]['publica']]);
        $this->assertTrue(Carbon::parse($anteriores[0]['ate'])->equalTo(Carbon::parse('2026-12-08 11:00:00')));

        $this->assertSame([$kidNovo, $kidAntigo], array_keys($this->chaves->publicadas()));
        Carbon::setTestNow('2026-12-08 11:00:01');
        $this->assertSame([$kidNovo], array_keys($this->chaves->publicadas()));
    }

    public function test_publicar_gera_mas_nao_troca(): void
    {
        $publicadas = $this->chaves->publicadas();
        $kid = array_key_first($publicadas);
        $this->plataforma('gpedocs', ['trocar_solicitada_em' => now()]);

        $this->assertSame($publicadas, $this->chaves->publicadas());
        $this->assertSame($kid, $this->linha('gpedocs')->kid);
        $this->assertNull($this->linha('gpedocs')->ultimo_uso_em, 'publicar não é usar');
    }

    public function test_ultimo_uso_no_maximo_uma_vez_por_minuto(): void
    {
        Carbon::setTestNow('2026-12-07 10:00:00');
        $this->chaves->propria();
        $primeiro = $this->linha('gpedocs')->ultimo_uso_em;

        Carbon::setTestNow('2026-12-07 10:00:59');
        $this->chaves->propria();
        $this->assertSame($primeiro, $this->linha('gpedocs')->ultimo_uso_em);

        Carbon::setTestNow('2026-12-07 10:01:01');
        $this->chaves->propria();
        $this->assertNotSame($primeiro, $this->linha('gpedocs')->ultimo_uso_em);
    }

    public function test_chave_que_o_app_key_nao_abre_e_erro_e_nao_outra_chave(): void
    {
        $this->plataforma('gpedocs', ['kid' => 'gpedocs-x', 'chave_privada' => 'cifrada-com-outro-app-key', 'chave_publica' => self::PUBLICA]);

        try {
            $this->chaves->propria();
            $this->fail('assinou com uma chave que não abre');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('APP_KEY', $e->getMessage());
        }
        $this->assertSame('gpedocs-x', $this->linha('gpedocs')->kid);
    }

    // ── As dos outros ────────────────────────────────────────────────────────────────────────

    public function test_a_do_gpe2_vem_do_landlord_com_cache_de_60_s_e_kid_novo_rebusca(): void
    {
        $this->vetorEmTodas();
        $this->assertSame(Base64Url::decodificar(self::PUBLICA), $this->chaves->publica('gpe2', 'teste1'));

        // O GPE2 trocou: o kid novo faz reler a linha na hora (e só uma vez por minuto).
        $nova = Base64Url::codificar(sodium_crypto_sign_publickey(sodium_crypto_sign_keypair()));
        $this->plataforma('gpe2', ['kid' => 'gpe2-novo', 'chave_publica' => $nova,
            'anteriores' => json_encode([['kid' => 'teste1', 'publica' => self::PUBLICA, 'ate' => now()->addDay()->toIso8601String()]])]);
        $this->assertSame(Base64Url::decodificar($nova), $this->chaves->publica('gpe2', 'gpe2-novo'));
        $this->assertNotNull($this->chaves->publica('gpe2', 'teste1'), 'a anterior continua aceita');

        $this->plataforma('gpe2', ['kid' => 'gpe2-outro']);
        $this->assertNull($this->chaves->publica('gpe2', 'gpe2-outro'), 'segunda rebusca no mesmo minuto não acontece');
    }

    public function test_a_do_portal_vem_do_jwks_com_cache_e_rebusca_limitada(): void
    {
        $this->vetorEmTodas(self::JWKS_DO_PORTAL);
        Http::fake([self::JWKS_DO_PORTAL => Http::response($this->jwks())]);

        $this->assertSame(Base64Url::decodificar(self::PUBLICA), $this->chaves->publica('portal', 'teste1'));
        $this->assertNotNull($this->chaves->publica('portal', 'teste1'));
        Http::assertSentCount(1);

        $this->assertNull($this->chaves->publica('portal', 'desconhecido'));
        $this->assertNull($this->chaves->publica('portal', 'desconhecido'));
        Http::assertSentCount(2);

        Carbon::setTestNow(now()->addSeconds(61));
        $this->assertNull($this->chaves->publica('portal', 'desconhecido'));
        Http::assertSentCount(3);
    }

    public function test_plataforma_sem_chave_nem_jwks_nao_tem_chave(): void
    {
        Http::fake();
        $this->assertNull($this->chaves->publica('portal', 'teste1'));
        Http::assertNothingSent();
    }

    // ── Rotas sem município ──────────────────────────────────────────────────────────────────

    public function test_jwks_em_qualquer_host_sem_tenant_e_sem_a_privada(): void
    {
        $resposta = $this->get('http://qualquer.gpedocs.com.br/.well-known/jwks.json')->assertOk();

        $linha = $this->linha('gpedocs');
        $resposta->assertExactJson(['keys' => [['kty' => 'OKP', 'crv' => 'Ed25519', 'x' => $linha->chave_publica, 'kid' => $linha->kid, 'use' => 'sig', 'alg' => 'EdDSA']]]);
        $this->assertStringContainsString('public', $resposta->headers->get('Cache-Control'));
        $this->assertStringContainsString('max-age=300', $resposta->headers->get('Cache-Control'));
        $this->assertStringNotContainsString($linha->chave_privada, $resposta->getContent());

        $this->get('http://localhost/.well-known/jwks.json')->assertOk()->assertJsonPath('keys.0.kid', $linha->kid);
    }

    public function test_ping_aceita_outra_plataforma_sem_conferir_municipio(): void
    {
        $this->vetorEmTodas(self::JWKS_DO_PORTAL);
        Http::fake([self::JWKS_DO_PORTAL => Http::response($this->jwks())]);
        $tokens = app(TokenPlataforma::class);
        $agora = now()->getTimestamp();
        $de = fn (string $iss, string $aud = 'gpedocs') => ['Authorization' => 'Bearer '.$tokens->assinar(
            ['iss' => $iss, 'aud' => $aud, 'mun' => 'qualquer', 'iat' => $agora, 'exp' => $agora + 60])];

        $this->getJson('http://outro.gpedocs.com.br/api/plataforma/ping', $de('gpe2'))
            ->assertOk()->assertExactJson(['plataforma' => 'gpedocs', 'de' => 'gpe2']);
        $this->getJson('http://outro.gpedocs.com.br/api/plataforma/ping', $de('portal'))
            ->assertOk()->assertExactJson(['plataforma' => 'gpedocs', 'de' => 'portal']);

        $this->getJson('http://outro.gpedocs.com.br/api/plataforma/ping', $de('gpedocs'))->assertUnauthorized();
        $this->getJson('http://outro.gpedocs.com.br/api/plataforma/ping', $de('gpe2', 'portal'))->assertUnauthorized();
        $this->getJson('http://outro.gpedocs.com.br/api/plataforma/ping')->assertUnauthorized();
        $this->getJson('http://outro.gpedocs.com.br/api/plataforma/ping', ['Authorization' => 'Bearer token-de-sistema-integrado'])->assertUnauthorized();
    }
}
