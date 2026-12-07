<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Models\SistemaIntegrado;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Valida o API token do sistema externo no header Authorization: Bearer <token>.
 * Em sucesso, injeta `sistema_integrado` no request (acessivel via $request->attributes->get).
 * Em falha, retorna 401 com JSON.
 *
 * Token de plataforma (ADR-0033 do portal): um JWT (tem pontos; o token de Sistema Integrado
 * não tem) vai para AutenticaPlataforma, com os `iss` dos parâmetros da rota (`sistema.api:gpe2`).
 * O Sistema Integrado fica para terceiros: o código reservado a uma plataforma (gpe2) não entra
 * mais por ele.
 */
class AutenticaSistemaIntegrado
{
    public function __construct(private AutenticaPlataforma $plataforma) {}

    public function handle(Request $request, Closure $next, string ...$plataformas): Response
    {
        $token = $this->extrairToken($request);

        if (! $token) {
            return response()->json([
                'erro'    => 'Token de autenticação ausente.',
                'detalhe' => 'Envie o header: Authorization: Bearer {seu_token}',
            ], 401);
        }

        if (substr_count($token, '.') === 2) {
            return $this->plataforma->handle($request, $next, ...$plataformas);
        }

        $sistema = SistemaIntegrado::autenticar($token);

        if (! $sistema || in_array($sistema->codigo, (array) config('plataforma.sistema_origem'), true)) {
            return response()->json([
                'erro'    => 'Token inválido, expirado ou sistema inativo.',
            ], 401);
        }

        $request->attributes->set('sistema_integrado', $sistema);

        return $next($request);
    }

    private function extrairToken(Request $request): ?string
    {
        $header = $request->header('Authorization', '');
        if (str_starts_with(strtolower($header), 'bearer ')) {
            return trim(substr($header, 7));
        }
        // Fallback: header customizado (pra clients legados)
        return $request->header('X-Api-Token');
    }
}
