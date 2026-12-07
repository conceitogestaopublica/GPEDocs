<?php

declare(strict_types=1);

namespace Tests;

use App\Http\Middleware\ResolveTenant;
use App\Models\Tenant;
use App\Services\Plataforma\TokenPlataforma;
use App\Tenant\TenantContext;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * A tabela `plataformas` do landlord (ADR-0033 do portal), com o schema do contrato — a migration
 * de verdade é do GPE2. Nos testes, a conexão `landlord` aponta para o Postgres descartável
 * (LANDLORD_DB_HOST/PORT/DATABASE/USERNAME/PASSWORD iguais aos DB_*); NUNCA para o landlord real.
 */
trait PlataformasNoLandlord
{
    // Vetor comum dos três sistemas (seed = 32 bytes 0x07).
    protected const SEED = 'BwcHBwcHBwcHBwcHBwcHBwcHBwcHBwcHBwcHBwcHBwc';

    protected const PUBLICA = '6kpsY-KcUgq-9VB7Ey7F-ZVHdq6-vnuSQh7qaRRG0iw';

    private bool $plataformasCriadas = false;

    protected function criarPlataformas(): void
    {
        // Só no banco descartável dos testes: a conexão landlord tem de ser a mesma do default.
        $landlord = config('database.connections.landlord');
        $teste = config('database.connections.'.config('database.default'));
        foreach (['host', 'port', 'database'] as $campo) {
            if ((string) $landlord[$campo] !== (string) ($teste[$campo] ?? '')) {
                $this->markTestSkipped('A conexão landlord tem de apontar para o banco descartável dos testes (LANDLORD_DB_*).');
            }
        }
        $this->plataformasCriadas = true;
        $schema = Schema::connection('landlord');
        $schema->dropIfExists('plataformas');
        $schema->create('plataformas', function (Blueprint $t) {
            $t->string('codigo', 20)->primary();
            $t->string('kid', 40)->nullable();
            $t->text('chave_privada')->nullable();
            $t->string('chave_publica', 64)->nullable();
            $t->jsonb('anteriores')->default('[]');
            $t->string('jwks_url', 500)->nullable();
            $t->timestampTz('trocar_solicitada_em')->nullable();
            $t->timestampTz('ultimo_uso_em')->nullable();
            $t->timestampsTz();
        });
        foreach (['gpe2', 'gpedocs', 'portal'] as $codigo) {
            DB::connection('landlord')->table('plataformas')->insert(['codigo' => $codigo, 'created_at' => now(), 'updated_at' => now()]);
        }
    }

    protected function apagarPlataformas(): void
    {
        if ($this->plataformasCriadas) {
            Schema::connection('landlord')->dropIfExists('plataformas');
        }
    }

    protected function plataforma(string $codigo, array $valores): void
    {
        DB::connection('landlord')->table('plataformas')->where('codigo', $codigo)->update($valores);
    }

    /** O vetor comum como chave de todas: o GPE Docs assina, e o GPE2/portal "assinam" igual. */
    protected function vetorEmTodas(?string $jwksDoPortal = null): void
    {
        $this->plataforma('gpedocs', ['kid' => 'teste1', 'chave_privada' => Crypt::encryptString(self::SEED), 'chave_publica' => self::PUBLICA]);
        $this->plataforma('gpe2', ['kid' => 'teste1', 'chave_publica' => self::PUBLICA]);
        $this->plataforma('portal', ['jwks_url' => $jwksDoPortal ?? 'http://172.17.0.1:3001/.well-known/jwks.json']);
    }

    protected function jwks(string $kid = 'teste1', string $publica = self::PUBLICA): array
    {
        return ['keys' => [['kty' => 'OKP', 'crv' => 'Ed25519', 'x' => $publica, 'kid' => $kid, 'use' => 'sig', 'alg' => 'EdDSA']]];
    }

    /** O município que o ResolveTenant teria achado pelo endereço, sem trocar a conexão. */
    protected function noMunicipio(string $subdominio = 'paraguacu'): void
    {
        $this->withoutMiddleware(ResolveTenant::class);
        $contexto = new TenantContext;
        (fn () => $this->tenant = (new Tenant)->forceFill(['subdomain' => $subdominio]))->call($contexto);
        $this->app->instance(TenantContext::class, $contexto);
    }

    /** Cabeçalhos com o token que a plataforma `$iss` mandaria (a chave de teste é a de todas). */
    protected function tokenDe(string $iss, string $mun = 'paraguacu'): array
    {
        $agora = now()->getTimestamp();
        $token = app(TokenPlataforma::class)->assinar(['iss' => $iss, 'aud' => 'gpedocs', 'mun' => $mun, 'iat' => $agora, 'exp' => $agora + 60]);

        return ['Authorization' => 'Bearer '.$token, 'Accept' => 'application/json'];
    }
}
