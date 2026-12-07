<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\Plataforma\ChavesPlataforma;
use App\Services\Plataforma\TokenPlataforma;
use App\Services\Plataforma\TokenPlataformaInvalido;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

/**
 * Rotas da confiança entre plataformas (ADR-0033 do portal) que valem em qualquer endereço do
 * GPE Docs, sem município (o ResolveTenant deixa passar).
 */
class PlataformaController extends Controller
{
    /** GET /.well-known/jwks.json — as chaves públicas do GPE Docs (a atual e as anteriores válidas). */
    public function jwks(ChavesPlataforma $chaves): JsonResponse
    {
        $keys = [];
        foreach ($chaves->publicadas() as $kid => $publica) {
            $keys[] = ['kty' => 'OKP', 'crv' => 'Ed25519', 'x' => $publica, 'kid' => $kid, 'use' => 'sig', 'alg' => 'EdDSA'];
        }

        return response()->json(['keys' => $keys])->header('Cache-Control', 'public, max-age=300');
    }

    /**
     * GET /api/plataforma/ping — o "Testar ligação" do painel: só confere o token de outra
     * plataforma (assinatura, iss, aud e prazo; sem município) e não devolve dado nenhum.
     */
    public function ping(Request $request, TokenPlataforma $tokens): JsonResponse
    {
        try {
            $iss = $tokens->verificarLigacao((string) $request->bearerToken())['iss'];
        } catch (TokenPlataformaInvalido $e) {
            Log::info('Ping de plataforma recusado', ['motivo' => $e->getMessage()]);

            return response()->json(['erro' => 'Token de plataforma inválido.'], 401);
        }

        return response()->json(['plataforma' => config('plataforma.nome'), 'de' => $iss]);
    }
}
