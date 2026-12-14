<?php

declare(strict_types=1);

namespace App\Http\Controllers\Configuracao;

use App\Http\Controllers\Controller;
use App\Models\Ug;
use App\Support\IdentidadeVisual;
use App\Tenant\TenantStorage;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Inertia\Inertia;

/**
 * Configurações › Identidade visual (TR 4.22.1): cor predominante, brasão do município
 * e imagem de fundo da tela de acesso — e as duas imagens servidas sem login (a tela de
 * acesso é anterior ao login).
 */
class IdentidadeVisualController extends Controller
{
    public function index()
    {
        $r = DB::table('ged_identidade_visual')->first();

        return Inertia::render('Configuracao/IdentidadeVisual', [
            'identidade' => [
                'cor'          => $r?->cor_primaria ?? IdentidadeVisual::PADRAO,
                // ?proprio=1: só o brasão do município, nunca o de uma UG
                'brasao_url'   => $r?->brasao_path ? route('identidade.brasao') . '?proprio=1&v=' . substr(md5((string) $r->brasao_path), 0, 8) : null,
                'brasao_ug_id' => $r?->brasao_ug_id,
                'fundo_url'    => $r?->fundo_login_path ? route('identidade.fundo') . '?v=' . substr(md5((string) $r->fundo_login_path), 0, 8) : null,
            ],
            'ugs'    => Ug::withoutGlobalScopes()->where('ativo', true)->orderBy('codigo')->get(['id', 'codigo', 'nome', 'brasao_path'])
                ->map(fn ($u) => ['id' => $u->id, 'nome' => "{$u->codigo} · {$u->nome}", 'tem_brasao' => (bool) $u->brasao_path]),
            'padrao' => IdentidadeVisual::PADRAO,
        ]);
    }

    public function salvar(Request $request)
    {
        $d = $request->validate([
            'cor'           => ['required', 'regex:/^#[0-9a-fA-F]{6}$/'],
            'brasao'        => ['nullable', 'image', 'mimes:png,jpg,jpeg,webp', 'max:5120'],
            'remover_brasao' => ['nullable', 'boolean'],
            'brasao_ug_id'  => ['nullable', 'integer', 'exists:ugs,id'],
            'fundo'         => ['nullable', 'image', 'mimes:png,jpg,jpeg,webp', 'max:5120'],
            'remover_fundo' => ['nullable', 'boolean'],
        ]);
        $atual = DB::table('ged_identidade_visual')->first();
        $dados = ['cor_primaria' => IdentidadeVisual::corValida($d['cor']), 'brasao_ug_id' => $d['brasao_ug_id'] ?? null,
            'brasao_path' => $this->imagem($request, 'brasao', $atual?->brasao_path),
            'fundo_login_path' => $this->imagem($request, 'fundo', $atual?->fundo_login_path),
            'atualizado_por' => Auth::id(), 'updated_at' => now()];
        $atual ? DB::table('ged_identidade_visual')->where('id', $atual->id)->update($dados)
            : DB::table('ged_identidade_visual')->insert($dados + ['created_at' => now()]);
        IdentidadeVisual::esquecer();

        return back()->with('success', 'Identidade visual salva. As telas já usam a nova cor.');
    }

    /** Nova imagem (substitui a anterior), "remover_<campo>" (apaga) ou o caminho atual. */
    private function imagem(Request $request, string $campo, ?string $atual): ?string
    {
        if (! $request->boolean("remover_{$campo}") && ! $request->hasFile($campo)) {
            return $atual;
        }
        if ($atual) {
            Storage::disk('documentos')->delete($atual);
        }

        return $request->hasFile($campo) ? $request->file($campo)->store(TenantStorage::pasta('identidade'), 'documentos') : null;
    }

    /**
     * Brasão do município (tela de acesso, portal): o enviado na identidade visual ou, sem ele, o
     * de uma UG. Prévias da configuração: ?proprio=1 só o do município; ?ug= só o de uma UG (vazio,
     * a automática). O brasão já é público no portal.
     */
    public function brasao()
    {
        $path = request()->boolean('proprio') ? (IdentidadeVisual::atual()['brasao_path'] ?? null)
            : IdentidadeVisual::brasaoPath(request()->integer('ug') ?: null, request()->has('ug'));
        abort_unless($path && Storage::disk('documentos')->exists($path), 404);

        return Storage::disk('documentos')->response($path, null, ['Cache-Control' => 'public, max-age=3600']);
    }

    public function fundo()
    {
        $path = DB::table('ged_identidade_visual')->value('fundo_login_path');
        abort_unless($path && Storage::disk('documentos')->exists($path), 404);

        return Storage::disk('documentos')->response($path, null, ['Cache-Control' => 'public, max-age=3600']);
    }
}
