<?php

declare(strict_types=1);

namespace App\Http\Controllers\Configuracao;

use App\Http\Controllers\Controller;
use App\Models\Logradouro;
use App\Models\Ug;
use App\Models\UgTipo;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Inertia\Inertia;
use Inertia\Response;

class UgController extends Controller
{
    /** @var array<int,string> Regras comuns entre store e update (com excecao do unique do codigo) */
    private function regrasComuns(?int $ignoreId = null): array
    {
        $ignorar = $ignoreId ? ",{$ignoreId}" : '';
        return [
            // O endereço do portal é `{portal_slug}-portal.gpecloud.com.br`: o primeiro trecho de um
            // endereço tem no máximo 63 caracteres (56 + "-portal"). `admin` é o endereço central
            // do portal (admin-portal), de nenhum município.
            'portal_slug'         => ['nullable', 'string', 'max:56', 'regex:/^[a-z0-9]([a-z0-9-]*[a-z0-9])?$/', 'not_in:admin', 'unique:ugs,portal_slug'.$ignorar],
            'nome'                => ['required', 'string', 'max:200'],
            'tipo_id'             => ['required', 'integer', 'exists:ug_tipos,id'],
            'cnpj'                => ['nullable', 'string', 'max:18'],
            'cep'                 => ['nullable', 'string', 'max:9'],
            'logradouro'          => ['nullable', 'string', 'max:200'],
            'numero'              => ['nullable', 'string', 'max:20'],
            'complemento'         => ['nullable', 'string', 'max:100'],
            'bairro'              => ['nullable', 'string', 'max:100'],
            'cidade'              => ['nullable', 'string', 'max:100'],
            'uf'                  => ['nullable', 'string', 'size:2'],
            'telefone'            => ['nullable', 'string', 'max:50'],
            // Obrigatório e único na tabela `ugs`: sem a regra, o banco recusa e a tela dá erro 500.
            'email_institucional' => ['required', 'email', 'max:150', 'unique:ugs,email_institucional'.$ignorar],
            'site'                => ['nullable', 'string', 'max:150'],
            'brasao'              => ['nullable', 'image', 'mimes:png,jpg,jpeg', 'max:5120'], // 5MB
            'remover_brasao'      => ['nullable', 'boolean'],
            'banner'              => ['nullable', 'image', 'mimes:png,jpg,jpeg', 'max:10240'], // 10MB
            'remover_banner'      => ['nullable', 'boolean'],
            'banner_titulo'       => ['nullable', 'string', 'max:200'],
            'banner_subtitulo'    => ['nullable', 'string'],
            'banner_link_url'     => ['nullable', 'string', 'max:500'],
            'banner_link_label'   => ['nullable', 'string', 'max:60'],
            'banner_ativo'        => ['nullable', 'boolean'],
            'nivel_1_label'       => ['required', 'string', 'max:60'],
            'nivel_2_label'       => ['required', 'string', 'max:60'],
            'nivel_3_label'       => ['required', 'string', 'max:60'],
            'observacoes'         => ['nullable', 'string'],
        ];
    }

    /** @return \Illuminate\Support\Collection<int, UgTipo> */
    private function tipos()
    {
        return UgTipo::orderBy('id')->get(['id', 'nome']);
    }

    public function index(): Response
    {
        $ugs = Ug::withCount(['organograma', 'usuarios'])
            ->orderByDesc('ativo')
            ->orderBy('codigo')
            ->get();

        return Inertia::render('Configuracao/Ugs/Index', [
            'ugs' => $ugs,
        ]);
    }

    public function create(): Response
    {
        return Inertia::render('Configuracao/Ugs/Form', ['ug' => null, 'tipos' => $this->tipos()]);
    }

    public function edit($id): Response
    {
        $ug = Ug::with('logradouro.bairro.municipio.uf')->findOrFail($id);
        // toArray() devolve as colunas (incluindo logradouro_id, numero, complemento).
        // Spread enderecoArray() para anexar cep/logradouro/bairro/cidade/uf no shape
        // flat esperado pelo EnderecoForm.jsx.
        $payload = array_merge($ug->toArray(), $ug->enderecoArray());
        // URL temporaria do brasao (para preview no form)
        $payload['brasao_url'] = $ug->brasao_path
            ? route('configuracoes.ug.brasao', ['id' => $ug->id])
            : null;
        $payload['banner_url'] = $ug->banner_path
            ? route('configuracoes.ug.banner', ['id' => $ug->id])
            : null;

        return Inertia::render('Configuracao/Ugs/Form', ['ug' => $payload, 'tipos' => $this->tipos()]);
    }

    public function store(Request $request)
    {
        $rules = ['codigo' => ['required', 'string', 'max:20', 'unique:ugs,codigo']]
            + $this->regrasComuns();
        $validated = $request->validate($rules);
        $validated['portal_slug'] = $validated['portal_slug'] ?? null;

        $brasaoPath = null;
        if ($request->hasFile('brasao')) {
            $brasaoPath = $this->salvarBrasao($request->file('brasao'), $request->input('codigo'));
        }

        $bannerPath = null;
        if ($request->hasFile('banner')) {
            $bannerPath = $this->salvarBanner($request->file('banner'), $request->input('codigo'));
        }

        $dados = $this->dadosPersistencia($validated);
        $dados['brasao_path'] = $brasaoPath;
        $dados['banner_path'] = $bannerPath;
        $dados['ativo'] = true;

        Ug::create($dados);

        return redirect()->route('configuracoes.ugs.index')->with('success', 'UG cadastrada.');
    }

    public function update(Request $request, $id)
    {
        $ug = Ug::findOrFail($id);

        $rules = ['codigo' => ['required', 'string', 'max:20', 'unique:ugs,codigo,' . $ug->id]]
            + $this->regrasComuns($ug->id);
        $validated = $request->validate($rules);

        $dados = $this->dadosPersistencia($validated);

        // Remover brasao
        if ($request->boolean('remover_brasao') && $ug->brasao_path) {
            Storage::disk('documentos')->delete($ug->brasao_path);
            $dados['brasao_path'] = null;
        }

        // Novo brasao (substitui o anterior)
        if ($request->hasFile('brasao')) {
            if ($ug->brasao_path) {
                Storage::disk('documentos')->delete($ug->brasao_path);
            }
            $dados['brasao_path'] = $this->salvarBrasao($request->file('brasao'), $request->input('codigo'));
        }

        // Remover banner
        if ($request->boolean('remover_banner') && $ug->banner_path) {
            Storage::disk('documentos')->delete($ug->banner_path);
            $dados['banner_path'] = null;
        }

        // Novo banner (substitui o anterior)
        if ($request->hasFile('banner')) {
            if ($ug->banner_path) {
                Storage::disk('documentos')->delete($ug->banner_path);
            }
            $dados['banner_path'] = $this->salvarBanner($request->file('banner'), $request->input('codigo'));
        }

        $ug->update($dados);

        return redirect()->route('configuracoes.ugs.index')->with('success', 'UG atualizada.');
    }

    public function destroy($id)
    {
        $ug = Ug::withCount(['organograma', 'usuarios'])->findOrFail($id);

        if ($ug->organograma_count > 0 || $ug->usuarios_count > 0) {
            return back()->with('error',
                "Não é possível excluir: {$ug->organograma_count} unidade(s) no organograma, "
                . "{$ug->usuarios_count} usuário(s) vinculado(s). Use \"Inativar\" no lugar."
            );
        }

        if ($ug->brasao_path) {
            Storage::disk('documentos')->delete($ug->brasao_path);
        }

        $ug->delete();
        return back()->with('success', 'UG excluída.');
    }

    public function toggleAtivo($id)
    {
        $ug = Ug::findOrFail($id);
        $ug->update(['ativo' => ! $ug->ativo]);

        return back()->with('success', 'UG ' . ($ug->ativo ? 'reativada' : 'inativada') . '.');
    }

    /**
     * Serve o brasao como imagem (uso na tela de cadastro e nos PDFs HTML).
     */
    public function brasao($id)
    {
        $ug = Ug::findOrFail($id);

        if (! $ug->brasao_path || ! Storage::disk('documentos')->exists($ug->brasao_path)) {
            abort(404);
        }

        return Storage::disk('documentos')->response($ug->brasao_path);
    }

    /**
     * Filtra os campos validados para o shape persistivel na tabela `ugs`:
     * remove arquivos/flags auxiliares e converte os campos flat de endereco
     * (cep/logradouro/bairro/cidade/uf) em logradouro_id via firstOrCreate.
     */
    private function dadosPersistencia(array $validated): array
    {
        $logradouro = Logradouro::resolverFromFlat([
            'cep'        => $validated['cep']        ?? null,
            'logradouro' => $validated['logradouro'] ?? null,
            'bairro'     => $validated['bairro']     ?? null,
            'cidade'     => $validated['cidade']     ?? null,
            'uf'         => $validated['uf']         ?? null,
        ]);

        return collect($validated)
            ->except(['brasao', 'remover_brasao', 'banner', 'remover_banner',
                      'cep', 'logradouro', 'bairro', 'cidade', 'uf'])
            ->put('logradouro_id', $logradouro?->id)
            ->all();
    }

    private function salvarBrasao(\Illuminate\Http\UploadedFile $file, ?string $codigo): string
    {
        $slug = $codigo ? preg_replace('/[^a-z0-9]/', '-', strtolower($codigo)) : uniqid();
        $ext = $file->getClientOriginalExtension();
        $path = \App\Tenant\TenantStorage::pasta('brasoes') . '/' . $slug . '-' . substr(md5(uniqid()), 0, 6) . '.' . $ext;
        Storage::disk('documentos')->put($path, file_get_contents($file->getRealPath()));
        return $path;
    }

    /**
     * Serve o banner do portal cidadao como imagem (privado, no admin).
     * O banner publico no portal e servido via PortalController@banner.
     */
    public function banner($id)
    {
        $ug = Ug::findOrFail($id);

        if (! $ug->banner_path || ! Storage::disk('documentos')->exists($ug->banner_path)) {
            abort(404);
        }

        return Storage::disk('documentos')->response($ug->banner_path);
    }

    private function salvarBanner(\Illuminate\Http\UploadedFile $file, ?string $codigo): string
    {
        $slug = $codigo ? preg_replace('/[^a-z0-9]/', '-', strtolower($codigo)) : uniqid();
        $ext = $file->getClientOriginalExtension();
        $path = \App\Tenant\TenantStorage::pasta('banners') . '/' . $slug . '-' . substr(md5(uniqid()), 0, 6) . '.' . $ext;
        Storage::disk('documentos')->put($path, file_get_contents($file->getRealPath()));
        return $path;
    }
}
