<?php

declare(strict_types=1);

namespace App\Http\Controllers\Configuracao;

use App\Http\Controllers\Controller;
use App\Services\Importacao\EscolhaInvalidaException;
use App\Services\Importacao\OrigemIndisponivelException;
use App\Services\Importacao\UgsDoGpe2;
use App\Tenant\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * "Importar do GPE2" na lista de UGs: as gestoras do GPE2 do município, para marcar quais viram UG
 * (ou atualizam a UG já ligada) e, se for o caso, qual UG do mesmo tipo cada uma substitui. Só as
 * UGs — organograma e usuários continuam no `docs:importar-estrutura`.
 */
class UgImportacaoController extends Controller
{
    public function previa(): JsonResponse
    {
        try {
            return response()->json($this->importacao()->previa());
        } catch (OrigemIndisponivelException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
    }

    public function importar(Request $request): RedirectResponse
    {
        $d = $request->validate([
            'gestoras'         => ['required', 'array', 'min:1', 'max:200'],
            'gestoras.*.id'    => ['required', 'integer', 'distinct'],
            'gestoras.*.ug_id' => ['nullable', 'integer', 'exists:ugs,id'],
        ], ['gestoras.required' => 'Marque ao menos uma gestora.', 'gestoras.min' => 'Marque ao menos uma gestora.']);

        $escolhas = [];
        foreach ($d['gestoras'] as $g) {
            $escolhas[(int) $g['id']] = isset($g['ug_id']) ? (int) $g['ug_id'] : null;
        }
        $ugs = array_filter($escolhas);
        if (count($ugs) !== count(array_unique($ugs))) {
            throw ValidationException::withMessages(['gestoras' => 'A mesma UG foi escolhida para duas gestoras.']);
        }

        // Os erros voltam como erro de validação: aparecem dentro da janela, que continua aberta.
        try {
            $r = DB::transaction(fn () => $this->importacao()->importar($escolhas));
        } catch (OrigemIndisponivelException|EscolhaInvalidaException $e) {
            throw ValidationException::withMessages(['gestoras' => $e->getMessage()]);
        }

        return redirect()->route('configuracoes.ugs.index')->with('success',
            trim(count($r['mapa']) . ' UG(s) importada(s) do GPE2. ' . implode(' ', $r['avisos'])));
    }

    private function importacao(): UgsDoGpe2
    {
        $tenant = app(TenantContext::class)->get();
        abort_unless($tenant, 404);

        return UgsDoGpe2::doMunicipio($tenant);
    }
}
