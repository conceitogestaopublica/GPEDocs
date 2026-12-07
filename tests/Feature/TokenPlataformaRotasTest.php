<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Documento;
use App\Models\Ug;
use App\Models\User;
use App\Services\Plataforma\Base64Url;
use App\Services\Plataforma\TokenPlataforma;
use App\Services\WebhookDispatcher;
use Illuminate\Http\Client\Request as PedidoHttp;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\PlataformasNoLandlord;
use Tests\TestCase;

/**
 * Token de plataforma (ADR-0033 do portal) nas rotas: o portal entra na API do portal (só ele, e só
 * com o JWT), o GPE2 na de documentos (gravando como `gpe2`, com a UG pela gestora), terceiros
 * continuam com o Sistema Integrado, e o aviso de assinatura volta ao GPE2 do município assinado
 * pela chave do GPE Docs. As chaves ficam na tabela `plataformas` do landlord descartável.
 *
 * Precisa de Postgres migrado — ver o comentário de ExcluirContaCidadaoTest (mesmos comandos), com
 * a conexão landlord no mesmo banco (LANDLORD_DB_*).
 */
class TokenPlataformaRotasTest extends TestCase
{
    use PlataformasNoLandlord;

    private const JWKS_DO_PORTAL = 'http://portal.teste/.well-known/jwks.json';

    protected function setUp(): void
    {
        parent::setUp();
        if (config('database.connections.'.config('database.default').'.driver') !== 'pgsql') {
            $this->markTestSkipped('Precisa de Postgres migrado (ver ExcluirContaCidadaoTest).');
        }
        $this->criarPlataformas();
        $this->vetorEmTodas(self::JWKS_DO_PORTAL);
        DB::beginTransaction();
        config(['plataforma.gpe2_url_template' => 'https://{municipio}.maatgpecloud.com.br']);
        TokenPlataforma::esquecer();
        // O portal publica a mesma chave de teste no JWKS dele.
        Http::fake([self::JWKS_DO_PORTAL => Http::response($this->jwks())]);

        $this->noMunicipio('paraguacu');
    }

    protected function tearDown(): void
    {
        if (DB::transactionLevel() > 0) {
            DB::rollBack();
        }
        $this->apagarPlataformas();
        parent::tearDown();
    }

    private function ug(string $codigo, ?int $gestora = null): Ug
    {
        return Ug::create(['codigo' => $codigo, 'nome' => "Entidade {$codigo}", 'ativo' => true, 'portal_slug' => strtolower($codigo).Str::random(4),
            'email_institucional' => "{$codigo}@example.com", 'legado_orgao_id' => $gestora]);
    }

    // ── Quem entra onde ──────────────────────────────────────────────────────────────────────

    public function test_portal_entra_na_api_do_portal_sem_sistema_integrado(): void
    {
        $this->getJson('/api/portal/ugs', $this->tokenDe('portal'))->assertOk()->assertJsonStructure(['ugs']);
    }

    public function test_token_de_outro_municipio_recebe_401_sem_detalhe(): void
    {
        $this->getJson('/api/portal/ugs', $this->tokenDe('portal', 'outracidade'))
            ->assertUnauthorized()->assertExactJson(['erro' => 'Token de plataforma inválido.']);
    }

    public function test_cada_plataforma_so_no_seu_grupo_de_rotas(): void
    {
        $this->getJson('/api/portal/ugs', $this->tokenDe('gpe2'))->assertUnauthorized();
        $this->getJson('/api/integracoes/documentos/qualquer', $this->tokenDe('portal'))->assertUnauthorized();
    }

    public function test_api_do_portal_recusa_sistema_integrado_e_falta_de_token(): void
    {
        $this->sistemaIntegrado('portal-cidadao', 'token-antigo-do-portal');

        $this->getJson('/api/portal/ugs', ['Authorization' => 'Bearer token-antigo-do-portal'])
            ->assertUnauthorized()->assertExactJson(['erro' => 'Token de plataforma inválido.']);
        $this->getJson('/api/portal/ugs')->assertUnauthorized();
    }

    public function test_api_de_documentos_aceita_terceiro_e_recusa_o_codigo_reservado_ao_gpe2(): void
    {
        $this->sistemaIntegrado('tributario', 'token-do-tributario');
        $this->sistemaIntegrado('gpe2', 'token-antigo-do-gpe2');

        $this->getJson('/api/integracoes/documentos/nao-existe', ['Authorization' => 'Bearer token-do-tributario'])
            ->assertNotFound()->assertJson(['erro' => 'Documento não encontrado para este sistema.']);
        $this->getJson('/api/integracoes/documentos/nao-existe', ['Authorization' => 'Bearer token-antigo-do-gpe2'])
            ->assertUnauthorized();
    }

    public function test_chave_trocada_pelo_gpe2_vale_e_a_anterior_tambem_por_24_h(): void
    {
        $antigo = $this->tokenDe('gpe2');
        // O GPE2 trocou: a pública atual é outra, e a de teste foi para `anteriores`.
        $nova = Base64Url::codificar(sodium_crypto_sign_publickey(sodium_crypto_sign_keypair()));
        $this->plataforma('gpe2', ['kid' => 'gpe2-novo', 'chave_publica' => $nova,
            'anteriores' => json_encode([['kid' => 'teste1', 'publica' => self::PUBLICA, 'ate' => now()->addHours(24)->toIso8601String()]])]);
        Cache::flush();

        $this->getJson('/api/integracoes/documentos/x', $antigo)->assertNotFound();

        $this->plataforma('gpe2', ['anteriores' => json_encode([['kid' => 'teste1', 'publica' => self::PUBLICA, 'ate' => now()->subMinute()->toIso8601String()]])]);
        Cache::flush();
        $this->getJson('/api/integracoes/documentos/x', $antigo)->assertUnauthorized();
    }

    public function test_gpe2_entra_na_api_de_documentos_como_o_sistema_gpe2(): void
    {
        // Mesmo "testar ligação" do GPE2: 404 em JSON = token aceito.
        $this->getJson('/api/integracoes/documentos/teste-de-ligacao-gpe2', $this->tokenDe('gpe2'))
            ->assertNotFound()->assertJson(['erro' => 'Documento não encontrado para este sistema.']);
    }

    // ── UG pela gestora ──────────────────────────────────────────────────────────────────────

    public function test_arquivo_do_gpe2_acha_a_ug_pela_gestora_e_grava_como_gpe2(): void
    {
        Storage::fake('documentos');
        $ug = $this->ug('PMT', 4242);
        DB::table('ged_tipos_documentais')->insert(['nome' => 'Foto do servidor', 'ativo' => true, 'created_at' => now(), 'updated_at' => now()]);

        $resposta = $this->postJson('/api/integracoes/arquivos', [
            'tipo' => 'Foto do servidor', 'gestora_id' => 4242, 'numero' => 'FOTO-1', 'nome' => 'foto.png',
            'arquivo_base64' => base64_encode('png'), 'mime_type' => 'image/png',
        ], $this->tokenDe('gpe2'))->assertCreated()->assertJson(['sistema_origem' => 'gpe2']);

        $this->assertSame($ug->id, Documento::find($resposta->json('id'))->ug_id);
    }

    public function test_gestora_sem_ug_recebe_422(): void
    {
        $this->postJson('/api/integracoes/arquivos', [
            'tipo' => 'x', 'gestora_id' => 999999, 'numero' => 'N', 'nome' => 'n.png', 'arquivo_base64' => base64_encode('x'), 'mime_type' => 'image/png',
        ], $this->tokenDe('gpe2'))->assertStatus(422)->assertJsonPath('erro', fn ($e) => str_contains($e, 'gestora 999999'));
    }

    public function test_sem_ug_nem_gestora_recebe_422_de_validacao(): void
    {
        $this->postJson('/api/integracoes/arquivos', ['tipo' => 'x', 'numero' => 'N', 'nome' => 'n', 'arquivo_base64' => 'eA==', 'mime_type' => 'image/png'],
            $this->tokenDe('gpe2'))->assertStatus(422)->assertJsonValidationErrors(['ug_codigo', 'gestora_id']);
    }

    // ── Aviso de assinatura ──────────────────────────────────────────────────────────────────

    public function test_documento_do_gpe2_por_plataforma_tem_o_aviso_no_gpe2_do_municipio(): void
    {
        Storage::fake('documentos');
        $ug = $this->ug('PMA', 77);
        DB::table('ged_tipos_documentais')->insert(['nome' => 'Empenho', 'ativo' => true, 'created_at' => now(), 'updated_at' => now()]);
        User::forceCreate(['name' => 'Ordenador', 'email' => Str::random(8).'@example.com', 'password' => 'x', 'cpf' => '52998224725', 'ug_id' => $ug->id]);

        $resposta = $this->postJson('/api/integracoes/documentos', [
            'tipo' => 'Empenho', 'gestora_id' => 77, 'numero' => '2026/000001', 'nome' => 'Empenho 1',
            'pdf_base64' => base64_encode('%PDF-1.4'.str_repeat(' ', 200)), 'signatarios' => [['cpf' => '52998224725']],
            'callback_url' => 'https://ignorado.example.com/x',
        ], $this->tokenDe('gpe2'))->assertCreated();

        $documento = Documento::find($resposta->json('id'));
        $this->assertSame('gpe2', $documento->sistema_origem);
        $this->assertSame('gpe2', $documento->plataforma_origem);
        $this->assertSame('https://paraguacu.maatgpecloud.com.br/webhooks/gpedocs/receber', $documento->callback_url);
    }

    public function test_aviso_da_plataforma_vai_com_o_token_do_gpe_docs_e_o_sha_do_corpo(): void
    {
        Http::fake(['*' => Http::response(['success' => true])]);
        $documento = $this->documento(['plataforma_origem' => 'gpe2', 'callback_url' => 'https://paraguacu.maatgpecloud.com.br/webhooks/gpedocs/receber']);

        $this->assertTrue(app(WebhookDispatcher::class)->disparar($documento, 'assinatura.todas_concluidas'));

        Http::assertSent(function (PedidoHttp $pedido) {
            [$cab, $corpo, $ass] = explode('.', Str::after($pedido->header('Authorization')[0], 'Bearer '));
            $b64 = fn (string $p) => base64_decode(strtr($p, '-_', '+/'));
            $claims = json_decode($b64($corpo), true);
            $publica = $b64(self::PUBLICA);

            return sodium_crypto_sign_verify_detached($b64($ass), "{$cab}.{$corpo}", $publica)
                && $claims['iss'] === 'gpedocs' && $claims['aud'] === 'gpe2' && $claims['mun'] === 'paraguacu'
                && $claims['sha'] === Base64Url::codificar(hash('sha256', $pedido->body(), true))
                && $pedido->header('X-GpeDocs-Signature') === []
                && $pedido->header('X-GpeDocs-Evento') === ['assinatura.todas_concluidas'];
        });
    }

    public function test_documento_gpe2_de_antes_do_token_tambem_avisa_so_com_jwt(): void
    {
        Http::fake(['*' => Http::response(['success' => true])]);
        $this->sistemaIntegrado('gpe2', 'x', 'segredo');
        $documento = $this->documento(['callback_url' => 'https://paraguacu.maatgpecloud.com.br/webhooks/gpedocs/receber']);

        $this->assertTrue(app(WebhookDispatcher::class)->disparar($documento, 'assinatura.todas_concluidas'));

        Http::assertSent(fn (PedidoHttp $pedido) => str_starts_with($pedido->header('Authorization')[0] ?? '', 'Bearer ')
            && $pedido->header('X-GpeDocs-Signature') === []);
    }

    public function test_aviso_do_sistema_integrado_de_terceiro_continua_com_hmac(): void
    {
        Http::fake(['*' => Http::response(['success' => true])]);
        $this->sistemaIntegrado('tributario', 'x', 'segredo');
        $documento = $this->documento(['sistema_origem' => 'tributario', 'callback_url' => 'https://tributario.example.com/webhooks/gpedocs']);

        $this->assertTrue(app(WebhookDispatcher::class)->disparar($documento, 'assinatura.todas_concluidas'));

        Http::assertSent(fn (PedidoHttp $pedido) => $pedido->header('Authorization') === []
            && $pedido->header('X-GpeDocs-Signature')[0] === 'sha256='.hash_hmac('sha256', $pedido->body(), 'segredo'));
    }

    private function sistemaIntegrado(string $codigo, string $token, ?string $segredo = null): void
    {
        DB::table('ged_sistemas_integrados')->insert(['codigo' => $codigo, 'nome' => $codigo, 'api_token_hash' => hash('sha256', $token),
            'api_token_prefix' => substr($token, 0, 8), 'webhook_secret' => $segredo, 'ativo' => true, 'created_at' => now(), 'updated_at' => now()]);
    }

    private function documento(array $extra): Documento
    {
        $ug = $this->ug('PMW');
        $autor = User::forceCreate(['name' => 'Autor', 'email' => Str::random(8).'@example.com', 'password' => 'x']);
        $tipo = DB::table('ged_tipos_documentais')->insertGetId(['nome' => 'Empenho', 'ativo' => true, 'created_at' => now(), 'updated_at' => now()]);

        return Documento::create($extra + ['ug_id' => $ug->id, 'nome' => 'Empenho', 'tipo_documental_id' => $tipo, 'versao_atual' => 1, 'tamanho' => 1,
            'mime_type' => 'application/pdf', 'autor_id' => $autor->id, 'status' => 'em_assinatura', 'sistema_origem' => 'gpe2', 'numero_externo' => 'E-'.Str::random(6)]);
    }
}
