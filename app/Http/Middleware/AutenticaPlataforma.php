<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Models\SistemaIntegrado;
use App\Services\Plataforma\TokenPlataforma;
use App\Services\Plataforma\TokenPlataformaInvalido;
use App\Tenant\TenantContext;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;

/**
 * Token de plataforma (ADR-0033 do portal) no `Authorization: Bearer`: vale quando o `iss` está
 * nos parâmetros da rota (`plataforma:portal`) e o `mun` é o município deste endereço. Em sucesso,
 * injeta `plataforma` (o iss) e, para a plataforma que grava como um Sistema Integrado (config
 * plataforma.sistema_origem), o `sistema_integrado` dela. Falha → 401 sem detalhe (o motivo vai
 * para o log).
 */
class AutenticaPlataforma
{
    public function __construct(private TokenPlataforma $tokens, private TenantContext $tenant) {}

    public function handle(Request $request, Closure $next, string ...$plataformas): Response
    {
        try {
            $iss = $this->tokens->verificar((string) $request->bearerToken(), $plataformas, $this->tenant->subdomain())['iss'];
        } catch (TokenPlataformaInvalido $e) {
            Log::info('Token de plataforma recusado', ['motivo' => $e->getMessage(), 'rota' => $request->path()]);

            return response()->json(['erro' => 'Token de plataforma inválido.'], 401);
        }

        $request->attributes->set('plataforma', $iss);
        if ($codigo = config("plataforma.sistema_origem.{$iss}")) {
            // O cadastro, se existir, dá o nome de sempre; ativo ou não, a confiança vem da chave.
            $request->attributes->set('sistema_integrado', SistemaIntegrado::where('codigo', $codigo)->first()
                ?? new SistemaIntegrado(['codigo' => $codigo, 'nome' => strtoupper($codigo), 'ativo' => true]));
        }

        return $next($request);
    }
}
