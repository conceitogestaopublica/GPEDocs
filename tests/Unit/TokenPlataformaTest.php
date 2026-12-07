<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Services\Plataforma\Base64Url;
use App\Services\Plataforma\ChavesPlataforma;
use App\Services\Plataforma\TokenPlataforma;
use App\Services\Plataforma\TokenPlataformaInvalido;
use Illuminate\Support\Carbon;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Token de plataforma (ADR-0033 do portal). O vetor é o mesmo nos três sistemas: o que o portal
 * (node:crypto) e o GPE2 assinam, o GPE Docs confere — e vice-versa. As chaves vêm de uma
 * ChavesPlataforma de mentira (a de verdade, com o landlord, está em ChavesPlataformaTest).
 */
class TokenPlataformaTest extends TestCase
{
    // Vetor de teste comum (seed = 32 bytes 0x07).
    public const SEED = 'BwcHBwcHBwcHBwcHBwcHBwcHBwcHBwcHBwcHBwcHBwc';

    public const PUBLICA = '6kpsY-KcUgq-9VB7Ey7F-ZVHdq6-vnuSQh7qaRRG0iw';

    private const TOKEN = 'eyJhbGciOiJFZERTQSIsInR5cCI6IkpXVCIsImtpZCI6InRlc3RlMSJ9.eyJpc3MiOiJwb3J0YWwiLCJhdWQiOiJncGVkb2NzIiwibXVuIjoicGFyYWd1YWN1IiwiaWF0IjoxNzY3MjI1NjAwLCJleHAiOjE3NjcyMjU2NjB9.JP-KnnivIPCQ99JQKZU6JrSKDD9CNnGalGMWPSmFDl2BWkAexVlC4YSJLXcC93t8MQRp_HpG8LT8zrDxCtTcBA';

    private const CORPO = ['iss' => 'portal', 'aud' => 'gpedocs', 'mun' => 'paraguacu', 'iat' => 1767225600, 'exp' => 1767225660];

    private TokenPlataforma $tokens;

    protected function setUp(): void
    {
        parent::setUp();
        TokenPlataforma::esquecer();
        Carbon::setTestNow(Carbon::createFromTimestamp(self::CORPO['iat']));
        $this->tokens = new TokenPlataforma($this->chaves(['portal' => 'teste1', 'gpe2' => 'teste1']));
    }

    /** O vetor como chave do GPE Docs e das plataformas dadas (plataforma => kid). */
    private function chaves(array $kids): ChavesPlataforma
    {
        return new class($kids) extends ChavesPlataforma
        {
            public function __construct(private array $kids) {}

            public function propria(): array
            {
                return ['teste1', Base64Url::decodificar(TokenPlataformaTest::SEED)];
            }

            public function publica(string $plataforma, string $kid): ?string
            {
                return ($this->kids[$plataforma] ?? null) === $kid ? Base64Url::decodificar(TokenPlataformaTest::PUBLICA) : null;
            }
        };
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_confere_o_vetor_comum(): void
    {
        $this->assertSame(self::CORPO, $this->tokens->verificar(self::TOKEN, ['portal'], 'paraguacu'));
    }

    public function test_assina_igual_ao_vetor_comum(): void
    {
        $this->assertSame(self::TOKEN, $this->tokens->assinar(self::CORPO));
    }

    /** @return array<string, array{0: array, 1: list<string>, 2: string, 3?: int}> */
    public static function recusados(): array
    {
        return [
            'outro município' => [[], ['portal'], 'outracidade'],
            'iss sem acesso às rotas' => [[], ['gpe2'], 'paraguacu'],
            'aud de outra plataforma' => [['aud' => 'gpe2'], ['portal'], 'paraguacu'],
            'validade acima de 60 s' => [['exp' => self::CORPO['iat'] + 61], ['portal'], 'paraguacu'],
            'expirado além da folga' => [[], ['portal'], 'paraguacu', self::CORPO['exp'] + 31],
            'emitido no futuro além da folga' => [[], ['portal'], 'paraguacu', self::CORPO['iat'] - 31],
            'sem município resolvido' => [[], ['portal'], ''],
        ];
    }

    #[DataProvider('recusados')]
    public function test_recusa(array $troca, array $permitidos, string $municipio, ?int $agora = null): void
    {
        $token = $this->tokens->assinar(array_merge(self::CORPO, $troca));
        if ($agora !== null) {
            Carbon::setTestNow(Carbon::createFromTimestamp($agora));
        }

        $this->expectException(TokenPlataformaInvalido::class);
        $this->tokens->verificar($token, $permitidos, $municipio === '' ? null : $municipio);
    }

    public function test_aceita_dentro_da_folga_de_relogio(): void
    {
        Carbon::setTestNow(Carbon::createFromTimestamp(self::CORPO['exp'] + 30));

        $this->assertSame('portal', $this->tokens->verificar(self::TOKEN, ['portal'], 'paraguacu')['iss']);
    }

    public function test_recusa_assinatura_adulterada_e_chave_desconhecida(): void
    {
        [$cab, $corpo, $ass] = explode('.', self::TOKEN);
        $outroCorpo = Base64Url::codificar(json_encode(['mun' => 'outracidade'] + self::CORPO));

        foreach (["{$cab}.{$outroCorpo}.{$ass}", "{$cab}.{$corpo}.".strrev($ass), 'a.b.c', 'sem-pontos'] as $token) {
            try {
                $this->tokens->verificar($token, ['portal'], 'paraguacu');
                $this->fail("aceitou {$token}");
            } catch (TokenPlataformaInvalido) {
                $this->addToAssertionCount(1);
            }
        }

        $this->tokens = new TokenPlataforma($this->chaves(['portal' => 'outrakid']));
        $this->expectException(TokenPlataformaInvalido::class);
        $this->tokens->verificar(self::TOKEN, ['portal'], 'paraguacu');
    }

    public function test_ligacao_aceita_outra_plataforma_sem_conferir_o_municipio(): void
    {
        $this->assertSame('portal', $this->tokens->verificarLigacao(self::TOKEN)['iss']);

        $doProprio = $this->tokens->assinar(['iss' => 'gpedocs'] + self::CORPO);
        $this->expectException(TokenPlataformaInvalido::class);
        $this->tokens->verificarLigacao($doProprio);
    }

    public function test_para_chamar_tira_o_municipio_do_endereco_e_reaproveita_por_45_s(): void
    {
        $token = $this->tokens->paraChamar('gpe2', 'https://paraguacu.maatgpecloud.com.br/webhooks/gpedocs/receber');
        $corpo = json_decode(base64_decode(strtr(explode('.', $token)[1], '-_', '+/')), true);
        $this->assertSame(['iss' => 'gpedocs', 'aud' => 'gpe2', 'mun' => 'paraguacu', 'iat' => self::CORPO['iat'], 'exp' => self::CORPO['iat'] + 60], $corpo);

        Carbon::setTestNow(Carbon::createFromTimestamp(self::CORPO['iat'] + 45));
        $this->assertSame($token, $this->tokens->paraChamar('gpe2', 'https://paraguacu.maatgpecloud.com.br/outra'));
        Carbon::setTestNow(Carbon::createFromTimestamp(self::CORPO['iat'] + 46));
        $this->assertNotSame($token, $this->tokens->paraChamar('gpe2', 'https://paraguacu.maatgpecloud.com.br/outra'));
    }

    public function test_com_corpo_leva_o_sha_e_nao_reaproveita(): void
    {
        $um = $this->tokens->paraChamar('gpe2', 'http://localhost:8080/webhooks/gpedocs/receber', '{"a":1}');
        $corpo = json_decode(base64_decode(strtr(explode('.', $um)[1], '-_', '+/')), true);

        $this->assertSame('localhost', $corpo['mun']);
        $this->assertSame(Base64Url::codificar(hash('sha256', '{"a":1}', true)), $corpo['sha']);
        $this->assertNotSame($um, $this->tokens->paraChamar('gpe2', 'http://localhost:8080/webhooks/gpedocs/receber', '{"a":2}'));
    }

    public function test_municipio_da_url(): void
    {
        $this->assertSame('paraguacu', TokenPlataforma::municipioDaUrl('https://Paraguacu.maatgpecloud.com.br/x'));
        $this->assertSame('localhost', TokenPlataforma::municipioDaUrl('http://localhost:8080'));
        $this->assertSame('localhost', TokenPlataforma::municipioDaUrl('http://172.17.0.1:8080/x'));
    }
}
