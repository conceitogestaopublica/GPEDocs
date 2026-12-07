<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Assinatura;
use App\Models\Documento;
use App\Models\SistemaIntegrado;
use App\Models\SolicitacaoAssinatura;
use App\Models\TipoDocumental;
use App\Models\User;
use App\Models\Versao;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Endpoint REST para sistemas externos (GPE, RH, patrimonio, etc) enviarem
 * documentos para assinatura digital + arquivamento no GPE Docs.
 *
 * POST /api/integracoes/documentos
 *   Headers: Authorization: Bearer {token}
 *   Body (JSON):
 *     {
 *       "tipo": "empenho",                       // codigo do tipo documental no GPE Docs
 *       "ug_codigo": "UG-001",                   // codigo da UG (multi-tenant)
 *       "gestora_id": 3,                         // ou: id da gestora no GPE2 (ugs.legado_orgao_id)
 *       "numero": "2026/000123",                 // numero externo do sistema
 *       "nome": "Empenho 2026/000123",           // nome de exibicao
 *       "descricao": "...",
 *       "metadados": { ... }                     // chave/valor JSON livre
 *       "pdf_base64": "JVBERi0...",              // PDF em base64
 *       "signatarios": [
 *         { "cpf": "12345678900", "ordem": 1 },
 *         { "cpf": "98765432100", "ordem": 2 }
 *       ],
 *       "callback_url": "https://gpe.exemplo.com/webhooks/assinatura", // ignorado com token de plataforma
 *       "pasta_codigo": "EMPENHOS"               // opcional — pasta de arquivamento
 *     }
 *
 * Retorna:
 *   201 { "id": 42, "numero_externo": "2026/000123", "url_visualizacao": "...",
 *         "signatarios": [...] }
 */
class IntegracaoDocumentoController extends Controller
{
    public function store(Request $request): JsonResponse
    {
        /** @var SistemaIntegrado $sistema */
        $sistema = $request->attributes->get('sistema_integrado');
        // Token de plataforma (ADR-0033 do portal): o aviso vai para a plataforma, assinado pela chave.
        $plataforma = $request->attributes->get('plataforma');

        $validated = $request->validate([
            'tipo'           => ['required', 'string', 'max:100'],
            'ug_codigo'      => ['required_without:gestora_id', 'nullable', 'string', 'max:20'],
            'gestora_id'     => ['required_without:ug_codigo', 'nullable', 'integer'],
            'numero'         => ['required', 'string', 'max:100'],
            'nome'           => ['required', 'string', 'max:255'],
            'descricao'      => ['nullable', 'string'],
            'metadados'      => ['nullable', 'array'],
            'pdf_base64'     => ['required', 'string'],
            'signatarios'    => ['required', 'array', 'min:1'],
            'signatarios.*.cpf'   => ['required', 'string', 'min:11', 'max:14'],
            'signatarios.*.ordem' => ['nullable', 'integer', 'min:1'],
            'signatarios.*.email' => ['nullable', 'email', 'max:200'],
            // Signatário externo (cidadão, empresa): recebe link /assinar/{token}, faz cadastro e assina.
            'signatarios.*.externo'  => ['nullable', 'boolean'],
            'signatarios.*.nome'     => ['required_if_accepted:signatarios.*.externo', 'nullable', 'string', 'min:3', 'max:200'],
            'signatarios.*.telefone' => ['nullable', 'string', 'max:30'],
            'responsavel_cpf'        => ['nullable', 'string', 'min:11', 'max:14'],
            // Agrupa os externos de vários documentos num link só (ex.: empenhos do mesmo dia).
            'pacote'                 => ['nullable', 'string', 'max:100'],
            'pacote_titulo'          => ['nullable', 'string', 'max:200'],
            'notificar'              => ['nullable', 'boolean'],
            'signatarios.*.signature_position'        => ['nullable', 'array'],
            'signatarios.*.signature_position.page'   => ['nullable', 'integer'],
            'signatarios.*.signature_position.x'      => ['nullable', 'numeric'],
            'signatarios.*.signature_position.y'      => ['nullable', 'numeric'],
            'signatarios.*.signature_position.w'      => ['nullable', 'numeric'],
            'signatarios.*.signature_position.h'      => ['nullable', 'numeric'],
            'callback_url'   => ['nullable', 'url', 'max:500'],
            'pasta_codigo'   => ['nullable', 'string', 'max:100'],
            'sequencial'     => ['nullable', 'boolean'], // true: cada signatario so assina apos os de ordem menor
        ]);

        // 1. Resolve UG por codigo (ou pela gestora do GPE2) — consultas antes da transação:
        //    os 422 abaixo saíam com a transação aberta.
        $ug = $this->ugDaChamada($validated);
        if (! $ug instanceof \App\Models\Ug) {
            return $ug;
        }

        // 2. Resolve tipo documental — busca por nome (case-insensitive) ou por sistema_origem
        $tipoDoc = TipoDocumental::where('ativo', true)
            ->where(function ($q) use ($validated, $sistema) {
                $q->whereRaw('LOWER(nome) = ?', [strtolower($validated['tipo'])])
                  ->orWhere(function ($q2) use ($validated, $sistema) {
                      $q2->where('sistema_origem', $sistema->codigo)
                         ->whereRaw('LOWER(nome) = ?', [strtolower($validated['tipo'])]);
                  });
            })
            ->first();
        if (! $tipoDoc) {
            return response()->json(['erro' => "Tipo documental não cadastrado: {$validated['tipo']}"], 422);
        }

        // 3. Resolve pasta (opcional)
        $pastaId = null;
        $pasta = null;
        if (! empty($validated['pasta_codigo'])) {
            $pasta = DB::table('ged_pastas')
                ->where('ug_id', $ug->id)
                ->whereRaw('LOWER(nome) = ?', [strtolower($validated['pasta_codigo'])])
                ->first();
            $pastaId = $pasta?->id;
        }

        try {
            DB::beginTransaction();

            // Idempotência: o reenvio do mesmo número (rede caiu, retry do sistema de origem)
            // devolve o documento já recebido em vez de criar outro. Só um documento
            // CANCELADO libera o número para um envio novo. O lock serializa dois envios
            // simultâneos do mesmo número (não há índice único: bases antigas já podem ter
            // duplicados criados antes desta regra).
            DB::select('select pg_advisory_xact_lock(?)', [crc32("integracao:{$sistema->codigo}:{$validated['numero']}")]);
            $existente = $this->documentoDoSistema($sistema, $validated['numero'], ['solicitacoesAssinatura.assinaturas.signatario']);
            if ($existente && $existente->status !== 'cancelado') {
                DB::commit();
                $solicitacaoExistente = $existente->solicitacoesAssinatura->sortByDesc('id')->first();

                return response()->json([
                    'id'              => $existente->id,
                    'numero_externo'  => $existente->numero_externo,
                    'sistema_origem'  => $existente->sistema_origem,
                    'tipo'            => $tipoDoc->nome,
                    'ug'              => $ug->codigo,
                    'url_visualizacao'=> url("/documentos/{$existente->id}"),
                    'solicitacao_id'  => $solicitacaoExistente?->id,
                    'signatarios'     => $solicitacaoExistente?->assinaturas->map(fn ($a) => array_filter([
                        'id' => $a->id, 'cpf' => $a->signatario?->cpf ?? $a->cpf_signatario, 'ordem' => $a->ordem,
                        'externo' => $a->externo ?: null, 'link_assinatura' => $a->linkConvite(),
                    ], fn ($v) => $v !== null))->values()->all() ?? [],
                    'criado_em'       => $existente->created_at->toIso8601String(),
                    'reenvio'         => true,
                ], 200);
            }

            // 4. Resolve signatarios (cria User externo se CPF nao existe). Com `externo: true`
            //    não cria User: vira convite de assinatura por link (cadastro no portal).
            $assinaturasParaCriar = [];
            foreach ($validated['signatarios'] as $idx => $sig) {
                $cpf = preg_replace('/\D/', '', $sig['cpf']);

                if (! empty($sig['externo'])) {
                    if (! \App\Services\ConviteAssinaturaService::cpfValido($cpf)) {
                        DB::rollBack();
                        return response()->json(['erro' => "CPF inválido para o signatário externo {$sig['nome']}."], 422);
                    }
                    $assinaturasParaCriar[] = [
                        'user'    => null,
                        'externo' => ['nome' => $sig['nome'], 'cpf' => $cpf, 'email' => $sig['email'] ?? null, 'telefone' => $sig['telefone'] ?? null],
                        'ordem'   => $sig['ordem'] ?? ($idx + 1),
                        'signature_position' => $sig['signature_position'] ?? null,
                    ];
                    continue;
                }

                $user = User::porDocumento($cpf)->first();

                if (! $user) {
                    // Cria user externo (sem senha — precisa setar depois pra logar)
                    $user = User::create([
                        'name'     => 'Signatario ' . substr($cpf, 0, 3) . '...' . substr($cpf, -2),
                        'email'    => $sig['email'] ?? "ext-{$cpf}@externo.local",
                        'cpf'      => $cpf,
                        'password' => bcrypt(Str::random(32)),
                        'tipo'     => 'externo',
                        'ug_id'    => $ug->id,
                    ]);
                }

                $assinaturasParaCriar[] = [
                    'user'  => $user,
                    'ordem' => $sig['ordem'] ?? ($idx + 1),
                    'signature_position' => $sig['signature_position'] ?? null,
                ];
            }

            // Autor/solicitante: tem de ser usuário do GED. Por padrão é o 1º signatário
            // interno; só com externos, o sistema informa o servidor que envia (responsavel_cpf).
            $responsavel = ! empty($validated['responsavel_cpf'])
                ? User::porDocumento($validated['responsavel_cpf'])->first()
                : collect($assinaturasParaCriar)->pluck('user')->filter()->first();
            if (! $responsavel) {
                DB::rollBack();
                return response()->json(['erro' => ! empty($validated['responsavel_cpf'])
                    ? 'responsavel_cpf não corresponde a um usuário do GPE Docs.'
                    : 'Todos os signatários são externos: informe responsavel_cpf (servidor que envia o documento).'], 422);
            }

            // 5. Decode + persiste PDF
            $pdfBytes = base64_decode($validated['pdf_base64'], true);
            if ($pdfBytes === false || strlen($pdfBytes) < 100) {
                DB::rollBack();
                return response()->json(['erro' => 'pdf_base64 inválido ou vazio.'], 422);
            }

            $filename = 'integracao-' . $sistema->codigo . '-' . str_replace(['/','\\'], '-', $validated['numero']) . '.pdf';
            $path = \App\Tenant\TenantStorage::pasta('documentos') . '/' . date('Y/m') . '/' . uniqid() . '-' . $filename;
            Storage::disk('documentos')->put($path, $pdfBytes);

            // 6. Cria Documento
            // Status `em_assinatura` indica que o doc tem signatarios pre-estabelecidos
            // pela integracao — nao precisa de etapa manual de "Solicitar Assinatura".
            $documento = Documento::create([
                'ug_id'              => $ug->id,
                'nome'               => $validated['nome'],
                'descricao'          => $validated['descricao'] ?? null,
                'tipo_documental_id' => $tipoDoc->id,
                'pasta_id'           => $pastaId,
                'versao_atual'       => 1,
                'tamanho'            => strlen($pdfBytes),
                'mime_type'          => 'application/pdf',
                'autor_id'           => $responsavel->id,
                'status'             => 'em_assinatura',
                'sistema_origem'     => $sistema->codigo,
                'numero_externo'     => $validated['numero'],
                'metadados_externos' => $validated['metadados'] ?? null,
                'callback_url'       => $this->avisoDaPlataforma($plataforma) ?? $validated['callback_url'] ?? null,
            ] + ($plataforma ? ['plataforma_origem' => $plataforma] : []));

            Versao::create([
                'documento_id' => $documento->id,
                'versao'       => 1,
                'arquivo_path' => $path,
                'tamanho'      => strlen($pdfBytes),
                'hash_sha256'  => hash('sha256', $pdfBytes),
                'autor_id'     => $responsavel->id,
                'comentario'   => "Recebido via API de {$sistema->nome}",
            ]);

            // 7. Cria SolicitacaoAssinatura + Assinaturas (uma por signatario, com ordem)
            $solicitante = $responsavel;
            $solicitacao = SolicitacaoAssinatura::create([
                'documento_id'   => $documento->id,
                'solicitante_id' => $solicitante->id,
                'status'         => 'pendente',
                'mensagem'       => "Documento {$validated['numero']} enviado por {$sistema->nome} para assinatura.",
                'sequencial'     => (bool) ($validated['sequencial'] ?? false),
            ]);

            $pacote = ! empty($validated['pacote']) && collect($assinaturasParaCriar)->contains(fn ($a) => $a['user'] === null)
                ? app(\App\Services\PacoteAssinaturaService::class)->obter(
                    $validated['pacote_titulo'] ?? "Documentos de {$sistema->nome} ({$validated['pacote']})",
                    $responsavel->id, $sistema->codigo, $validated['pacote'])
                : null;

            $assinaturasResp = [];
            foreach ($assinaturasParaCriar as $a) {
                if ($a['user'] === null) {
                    $ass = app(\App\Services\ConviteAssinaturaService::class)
                        ->criar($solicitacao, $documento, $a['externo'], (int) $a['ordem'], $a['signature_position']);
                    $conviteDoPacote = $pacote ? app(\App\Services\PacoteAssinaturaService::class)->vincular($pacote, $ass) : null;
                    $assinaturasResp[] = array_filter([
                        'id'              => $ass->id,
                        'cpf'             => $ass->cpf_signatario,
                        'ordem'           => $a['ordem'],
                        'externo'         => true,
                        'link_assinatura' => $ass->linkConvite(),
                        'link_pacote'     => $conviteDoPacote?->link(),
                    ], fn ($v) => $v !== null);
                    continue;
                }

                $ass = Assinatura::create([
                    'solicitacao_id'     => $solicitacao->id,
                    'documento_id'       => $documento->id,
                    'signatario_id'      => $a['user']->id,
                    'ordem'              => $a['ordem'],
                    'status'             => 'pendente',
                    'email_signatario'   => $a['user']->email,
                    'signature_position' => $a['signature_position'] ?? null,
                ]);
                $assinaturasResp[] = [
                    'id'    => $ass->id,
                    'cpf'   => $a['user']->cpf,
                    'ordem' => $a['ordem'],
                ];
            }

            DB::commit();

            // Externos recebem o link por e-mail (em ordem, só os da vez); o link também
            // volta na resposta para o sistema de origem mandar por outro meio.
            // `notificar: false` segura o e-mail: o sistema manda o lote inteiro e depois
            // chama pacotes/{codigo}/notificar — um e-mail por pessoa com a lista completa.
            if (($validated['notificar'] ?? true) && collect($assinaturasParaCriar)->contains(fn ($a) => $a['user'] === null)) {
                $externosAvisar = $solicitacao->assinaturas()->where('tipo_signatario', 'externo')->get()
                    ->filter(fn ($ass) => app(\App\Services\FluxoAssinaturaService::class)->ehAVez($ass->setRelation('solicitacao', $solicitacao)));
                foreach ($externosAvisar as $ass) { // enviar() devolve false sem e-mail — each() pararia ali
                    // Em pacote: e-mail do link do pacote, no máximo um a cada poucos minutos
                    // (a API recebe um documento por chamada).
                    $ass->pacoteConvite
                        ? app(\App\Services\PacoteAssinaturaService::class)->enviar($ass->pacoteConvite)
                        : app(\App\Services\ConviteAssinaturaService::class)->enviar($ass->setRelation('documento', $documento));
                }
            }

            return response()->json([
                'id'              => $documento->id,
                'numero_externo'  => $documento->numero_externo,
                'sistema_origem'  => $documento->sistema_origem,
                'tipo'            => $tipoDoc->nome,
                'ug'              => $ug->codigo,
                'pasta'           => $pasta->nome ?? null,
                'url_visualizacao'=> url("/documentos/{$documento->id}"),
                'solicitacao_id'  => $solicitacao->id,
                'signatarios'     => $assinaturasResp,
                'criado_em'       => $documento->created_at->toIso8601String(),
            ], 201);
        } catch (\Throwable $e) {
            DB::rollBack();
            return response()->json([
                'erro'    => 'Falha ao processar documento.',
                'detalhe' => $e->getMessage(),
            ], 500);
        }
    }

    /**
     * Substitui o PDF do documento (nova versao). Bloqueado se alguma
     * assinatura ja foi feita — neste caso o sistema externo deve cancelar
     * o documento atual e enviar um novo.
     *
     * POST /api/integracoes/documentos/{numero}/versao
     *   Headers: Authorization: Bearer {token}
     *   Body (JSON):
     *     { "pdf_base64": "...", "comentario": "Correcao no valor" }
     */
    public function novaVersao(Request $request, string $numeroExterno): JsonResponse
    {
        $sistema = $request->attributes->get('sistema_integrado');

        $request->validate([
            'pdf_base64'          => ['required', 'string'],
            'comentario'          => ['nullable', 'string', 'max:500'],
            // Signatarios opcionais — se enviados, substituem os pendentes
            'signatarios'         => ['nullable', 'array', 'min:1'],
            'signatarios.*.cpf'   => ['required_with:signatarios', 'string', 'min:11', 'max:14'],
            'signatarios.*.ordem' => ['nullable', 'integer', 'min:1'],
            'signatarios.*.email' => ['nullable', 'email', 'max:200'],
            'signatarios.*.signature_position' => ['nullable', 'array'],
        ]);

        $documento = $this->documentoDoSistema($sistema, $numeroExterno, ['versoes']);

        if (! $documento) {
            return response()->json(['erro' => 'Documento não encontrado para este sistema.'], 404);
        }

        // Bloqueia se ja tem assinatura
        $jaAssinou = \App\Models\Assinatura::where('documento_id', $documento->id)
            ->whereIn('status', ['assinado', 'recusado'])
            ->exists();
        if ($jaAssinou) {
            return response()->json([
                'erro' => 'Não é possível substituir: já existe assinatura ou recusa registrada. Cancele e crie um novo documento.',
            ], 409);
        }

        $pdfBytes = base64_decode($request->input('pdf_base64'), true);
        if ($pdfBytes === false || strlen($pdfBytes) < 100) {
            return response()->json(['erro' => 'pdf_base64 inválido.'], 422);
        }

        $novosSigs = $request->input('signatarios', []);

        try {
            DB::beginTransaction();

            $proximaVersao = ($documento->versao_atual ?? 1) + 1;
            $filename = 'integracao-' . $sistema->codigo . '-' . str_replace(['/','\\'], '-', $documento->numero_externo) . '-v' . $proximaVersao . '.pdf';
            $path = \App\Tenant\TenantStorage::pasta('documentos') . '/' . date('Y/m') . '/' . uniqid() . '-' . $filename;
            Storage::disk('documentos')->put($path, $pdfBytes);

            Versao::create([
                'documento_id' => $documento->id,
                'versao'       => $proximaVersao,
                'arquivo_path' => $path,
                'tamanho'      => strlen($pdfBytes),
                'hash_sha256'  => hash('sha256', $pdfBytes),
                'autor_id'     => $documento->autor_id,
                'comentario'   => $request->input('comentario') ?: "Nova versao via API ({$sistema->nome})",
            ]);

            $documento->update([
                'versao_atual' => $proximaVersao,
                'tamanho'      => strlen($pdfBytes),
            ]);

            // Substitui signatarios pendentes se o sistema externo enviou nova lista
            $signatariosResp = [];
            $substituidos = false;
            if (! empty($novosSigs)) {
                $solicitacao = $documento->solicitacoesAssinatura()
                    ->whereIn('status', ['pendente', 'em_andamento'])
                    ->latest('id')
                    ->first();

                if ($solicitacao) {
                    // Apaga assinaturas pendentes (nao mexe nas ja assinadas — bloqueio acima garante que nao ha)
                    \App\Models\Assinatura::where('solicitacao_id', $solicitacao->id)
                        ->where('status', 'pendente')
                        ->delete();

                    // Resolve users e cria novas
                    $assinaturasParaCriar = [];
                    foreach ($novosSigs as $idx => $sig) {
                        $cpf = preg_replace('/\D/', '', $sig['cpf']);
                        $user = User::porDocumento($cpf)->first();
                        if (! $user) {
                            $user = User::create([
                                'name'     => 'Signatario ' . substr($cpf, 0, 3) . '...' . substr($cpf, -2),
                                'email'    => $sig['email'] ?? "ext-{$cpf}@externo.local",
                                'cpf'      => $cpf,
                                'password' => bcrypt(Str::random(32)),
                                'tipo'     => 'externo',
                                'ug_id'    => $documento->ug_id,
                            ]);
                        }
                        $assinaturasParaCriar[] = [
                            'user'  => $user,
                            'ordem' => $sig['ordem'] ?? ($idx + 1),
                            'signature_position' => $sig['signature_position'] ?? null,
                        ];
                    }

                    foreach ($assinaturasParaCriar as $a) {
                        $ass = \App\Models\Assinatura::create([
                            'solicitacao_id'     => $solicitacao->id,
                            'documento_id'       => $documento->id,
                            'signatario_id'      => $a['user']->id,
                            'ordem'              => $a['ordem'],
                            'status'             => 'pendente',
                            'email_signatario'   => $a['user']->email,
                            'signature_position' => $a['signature_position'] ?? null,
                        ]);
                        $signatariosResp[] = ['id' => $ass->id, 'cpf' => $a['user']->cpf, 'ordem' => $a['ordem']];
                    }

                    // Solicitacao pode voltar pra "pendente" (nenhuma assinatura ainda)
                    $solicitacao->update(['status' => 'pendente']);
                    $substituidos = true;
                }
            }

            DB::commit();

            return response()->json([
                'numero_externo'           => $documento->numero_externo,
                'versao_atual'             => $proximaVersao,
                'tamanho'                  => strlen($pdfBytes),
                'visualizacao_url'         => url("/documentos/{$documento->id}"),
                'signatarios_substituidos' => $substituidos,
                'signatarios'              => $signatariosResp,
            ]);
        } catch (\Throwable $e) {
            DB::rollBack();
            return response()->json(['erro' => 'Falha ao salvar versão.', 'detalhe' => $e->getMessage()], 500);
        }
    }

    /**
     * Manda o e-mail do pacote aos externos — um por pessoa, com todos os documentos
     * do pacote. Usado depois de enviar o lote com `notificar: false`; só avisa quem
     * já tem algum documento na vez (em ordem, os demais recebem quando chegar a vez).
     *
     * POST /api/integracoes/pacotes/{codigo}/notificar
     */
    public function notificarPacote(Request $request, string $codigo): JsonResponse
    {
        $sistema = $request->attributes->get('sistema_integrado');

        $pacote = \App\Models\PacoteAssinatura::where('sistema_origem', $sistema->codigo)
            ->where('codigo_externo', $codigo)
            ->first();
        if (! $pacote) {
            return response()->json(['erro' => 'Pacote não encontrado para este sistema.'], 404);
        }

        $fluxo = app(\App\Services\FluxoAssinaturaService::class);
        $enviados = 0;
        foreach ($pacote->convites()->with('assinaturas.solicitacao')->get() as $convite) {
            $daVez = $convite->assinaturas->contains(fn ($a) => $a->status === 'pendente' && $fluxo->ehAVez($a));
            if ($daVez && app(\App\Services\PacoteAssinaturaService::class)->enviar($convite, true)) {
                $enviados++;
            }
        }

        return response()->json(['pacote' => $codigo, 'emails_enviados' => $enviados]);
    }

    /**
     * Reenvia o webhook de "todas_concluidas" pro sistema externo.
     * Util quando o cliente perdeu o callback original.
     *
     * POST /api/integracoes/documentos/{numero}/reenviar-webhook
     */
    public function reenviarWebhook(Request $request, string $numeroExterno): JsonResponse
    {
        $sistema = $request->attributes->get('sistema_integrado');

        $documento = $this->documentoDoSistema($sistema, $numeroExterno);

        if (! $documento) {
            return response()->json(['erro' => 'Documento não encontrado.'], 404);
        }

        if (! $documento->callback_url) {
            return response()->json(['erro' => 'Documento sem callback_url configurada.'], 422);
        }

        $solicitacao = $documento->solicitacoesAssinatura()->first();
        $todasAssinadas = $solicitacao
            && $solicitacao->assinaturas()->where('status', 'pendente')->doesntExist();

        if (! $todasAssinadas) {
            return response()->json([
                'erro' => 'Documento ainda tem assinaturas pendentes — webhook .todas_concluidas só é enviado depois de todas concluirem.',
            ], 422);
        }

        // For-ca a reenviar mesmo se ja foi
        $documento->update(['callback_executado' => false]);

        $sucesso = app(\App\Services\WebhookDispatcher::class)->disparar(
            $documento, 'assinatura.todas_concluidas',
            ['concluido_em' => $documento->concluido_em?->toIso8601String() ?: now()->toIso8601String(),
             'reenvio'      => true]
        );

        return response()->json([
            'sucesso' => $sucesso,
            'mensagem' => $sucesso ? 'Webhook reenviado com sucesso.' : 'Falha ao reenviar — confira os logs.',
        ], $sucesso ? 200 : 502);
    }

    /**
     * Status de um documento ja enviado — util pra GPE poliar antes do webhook.
     * GET /api/integracoes/documentos/{numero_externo}
     */
    public function show(Request $request, string $numeroExterno): JsonResponse
    {
        $sistema = $request->attributes->get('sistema_integrado');

        $documento = $this->documentoDoSistema($sistema, $numeroExterno, ['solicitacoesAssinatura.assinaturas']);

        if (! $documento) {
            return response()->json(['erro' => 'Documento não encontrado para este sistema.'], 404);
        }

        $solicitacao = $documento->solicitacoesAssinatura->first();
        $assinaturas = ($solicitacao?->assinaturas ?? collect())->map(fn ($a) => array_filter([
            'cpf'             => $a->signatario?->cpf ?? $a->cpf_signatario,
            'nome'            => $a->nome_exibicao,
            'ordem'           => $a->ordem,
            'status'          => $a->status,
            'assinado_em'     => $a->assinado_em?->toIso8601String(),
            'externo'         => $a->externo ?: null,
            'link_assinatura' => $a->linkConvite(),
            'codigo_verificacao' => $a->codigo_verificacao,
        ], fn ($v) => $v !== null));

        return response()->json([
            'id'              => $documento->id,
            'numero_externo'  => $documento->numero_externo,
            'status'          => $documento->status,
            'solicitacao'     => $solicitacao?->status,
            'assinaturas'     => $assinaturas,
            'todas_assinadas' => $assinaturas->where('status', 'pendente')->isEmpty(),
            'callback_executado' => (bool) $documento->callback_executado,
            'pdf_assinado_url'   => url("/documentos/{$documento->id}/download"),
            // Dois arquivos: cópia com carimbos e original com as assinaturas digitais
            'pdf_impressao_url'  => url("/documentos/{$documento->id}/download?copia=impressao"),
            'pdf_original_url'   => url("/documentos/{$documento->id}/download"),
            'visualizacao_url'   => url("/documentos/{$documento->id}"),
        ]);
    }

    /**
     * GET /api/integracoes/documentos/{numero}/pdf-assinado
     * Devolve o PDF cumulativamente assinado (com todas as assinaturas ICP
     * embutidas em PAdES-BES). O arquivo fica em Assinatura.arquivo_assinado_path
     * — pega-se da assinatura mais recente, que é a que contém todas anteriores.
     * Bloqueia se ainda houver assinaturas pendentes — a não ser com `?parcial=1`: aí devolve a versão
     * atual, com os quadros de quem já assinou (o sistema de origem mostra o andamento sem esperar todos).
     */
    public function downloadPdfAssinado(Request $request, string $numeroExterno)
    {
        $sistema = $request->attributes->get('sistema_integrado');

        $documento = $this->documentoDoSistema($sistema, $numeroExterno);

        if (! $documento) {
            return response()->json(['erro' => 'Documento não encontrado.'], 404);
        }

        if ($documento->status === 'cancelado') {
            return response()->json([
                'erro' => 'Documento cancelado. PDF assinado não disponível para download.',
            ], 410); // 410 Gone — recurso intencionalmente removido
        }

        $solicitacao = $documento->solicitacoesAssinatura()->latest('id')->first();
        $temPendente = $solicitacao
            ? $solicitacao->assinaturas()->where('status', 'pendente')->exists()
            : true;
        if ($temPendente && ! $request->boolean('parcial')) {
            return response()->json([
                'erro' => 'Documento ainda tem assinaturas pendentes.',
            ], 409);
        }

        // Dois arquivos (com ?parcial=1 e ninguém assinou: 404):
        //  - padrão / ?arquivo=impressao: cópia para impressão — com os quadros de
        //    assinatura desenhados, como o sistema de origem sempre recebeu;
        //  - ?arquivo=original: o original com as assinaturas digitais (o que se
        //    confere no validar.iti.gov.br).
        $original = $request->input('arquivo') === 'original';
        $relativo = $original ? $this->originalAssinado($documento) : $documento->caminhoImpressao();
        if (! $relativo && ! $original) {
            $relativo = $this->originalAssinado($documento); // assinaturas anteriores à cópia para impressão
        }

        if (! $relativo) {
            return response()->json([
                'erro' => 'PDF assinado não encontrado (assinaturas sem arquivo).',
            ], 404);
        }

        $path = Storage::disk('documentos')->path($relativo);
        if (! is_file($path)) {
            return response()->json([
                'erro' => 'Arquivo assinado não encontrado no storage: ' . $relativo,
            ], 404);
        }

        $filename = 'empenho-' . ($original ? 'original-assinado-' : 'assinado-') . str_replace(['/', '\\'], '-', $numeroExterno) . '.pdf';
        return response()->file($path, [
            'Content-Type'        => 'application/pdf',
            'Content-Disposition' => 'inline; filename="' . $filename . '"',
        ]);
    }

    /** Original assinado mais recente, só se alguém já assinou (senão null). */
    private function originalAssinado(Documento $documento): ?string
    {
        $caminho = $documento->caminhoOficial();

        return $caminho && $caminho !== $documento->versaoAtual?->arquivo_path ? $caminho : null;
    }

    /**
     * POST /api/integracoes/documentos/{numero}/cancelar
     *   Body: { "motivo": "Empenho editado/anulado em XYZ" }
     *
     * Marca o documento como cancelado, retira da pasta de arquivamento
     * (caso ja tivesse sido arquivado), cancela solicitacoes ativas e mantem
     * todo o historico de assinaturas + audit log preservado pra auditoria.
     */
    public function cancelar(Request $request, string $numeroExterno): JsonResponse
    {
        $sistema = $request->attributes->get('sistema_integrado');
        $request->validate(['motivo' => ['required', 'string', 'max:1000']]);

        $documento = $this->documentoDoSistema($sistema, $numeroExterno);

        if (! $documento) {
            return response()->json(['erro' => 'Documento não encontrado.'], 404);
        }

        if ($documento->status === 'cancelado') {
            return response()->json(['erro' => 'Documento já está cancelado.'], 409);
        }

        try {
            DB::beginTransaction();

            $pastaAnterior = $documento->pasta_id;
            $statusAnterior = $documento->status;

            // Cancela TODAS as solicitacoes do documento (inclusive 'concluida')
            // pra que ele saia do fluxo de assinaturas/concluidas no GED.
            // Assinaturas individuais já feitas (status='assinado') ficam preservadas.
            $documento->solicitacoesAssinatura()
                ->whereIn('status', ['pendente', 'em_andamento', 'concluida'])
                ->update(['status' => 'cancelada']);

            // Cancela assinaturas pendentes (signatarios que ainda nao assinaram)
            \App\Models\Assinatura::whereIn('solicitacao_id',
                    $documento->solicitacoesAssinatura()->pluck('id')
                )
                ->where('status', 'pendente')
                ->update(['status' => 'cancelada']);

            // Marca documento como cancelado e retira da pasta de arquivamento
            $documento->update([
                'status'   => 'cancelado',
                'pasta_id' => null,
            ]);

            // Audit log com snapshot do estado anterior
            \App\Models\AuditLog::create([
                'documento_id' => $documento->id,
                'usuario_id'   => null, // origem externa (sistema integrado)
                'acao'         => 'cancelado_via_integracao',
                'detalhes'     => [
                    'sistema'           => $sistema->codigo,
                    'motivo'            => $request->input('motivo'),
                    'status_anterior'   => $statusAnterior,
                    'pasta_anterior_id' => $pastaAnterior,
                    'numero_externo'    => $numeroExterno,
                ],
                'ip'         => $request->ip(),
                'user_agent' => $request->userAgent(),
            ]);

            DB::commit();

            return response()->json([
                'numero_externo' => $documento->numero_externo,
                'status'         => 'cancelado',
                'cancelado_em'   => now()->toIso8601String(),
                'mensagem'       => 'Documento cancelado, retirado da pasta de arquivamento e auditado. Assinaturas e histórico preservados.',
            ]);
        } catch (\Throwable $e) {
            DB::rollBack();
            return response()->json([
                'erro'    => 'Falha ao cancelar documento.',
                'detalhe' => $e->getMessage(),
            ], 500);
        }
    }

    /**
     * Arquiva um arquivo (imagem, PDF, anexo) SEM fluxo de assinatura.
     * Usado por sistemas externos (ex.: foto do servidor no RH) que só precisam
     * guardar o binário no GPE Docs como Documento oficial.
     *
     * Idempotente por (sistema_origem, ug, numero): reenviar o mesmo `numero`
     * cria uma nova Versao no documento existente (não duplica).
     *
     * POST /api/integracoes/arquivos
     *   { "tipo", "ug_codigo" (ou "gestora_id"), "numero", "nome", "arquivo_base64", "mime_type",
     *     "extensao"?, "pasta_codigo"?, "descricao"?, "classificacao"?, "metadados"? }
     */
    public function arquivar(Request $request): JsonResponse
    {
        /** @var SistemaIntegrado $sistema */
        $sistema = $request->attributes->get('sistema_integrado');

        $validated = $request->validate([
            'tipo'           => ['required', 'string', 'max:100'],
            'ug_codigo'      => ['required_without:gestora_id', 'nullable', 'string', 'max:20'],
            'gestora_id'     => ['required_without:ug_codigo', 'nullable', 'integer'],
            'numero'         => ['required', 'string', 'max:100'],
            'nome'           => ['required', 'string', 'max:255'],
            'arquivo_base64' => ['required', 'string'],
            'mime_type'      => ['required', 'string', 'max:100'],
            'extensao'       => ['nullable', 'string', 'max:10'],
            'pasta_codigo'   => ['nullable', 'string', 'max:100'],
            'descricao'      => ['nullable', 'string'],
            'classificacao'  => ['nullable', 'string', 'max:30'],
            'metadados'      => ['nullable', 'array'],
        ]);

        $ug = $this->ugDaChamada($validated);
        if (! $ug instanceof \App\Models\Ug) {
            return $ug;
        }

        $tipoDoc = TipoDocumental::where('ativo', true)
            ->whereRaw('LOWER(nome) = ?', [strtolower($validated['tipo'])])
            ->first();
        if (! $tipoDoc) {
            return response()->json(['erro' => "Tipo documental não cadastrado: {$validated['tipo']}"], 422);
        }

        $pastaId = null;
        if (! empty($validated['pasta_codigo'])) {
            $pasta = DB::table('ged_pastas')
                ->where('ug_id', $ug->id)
                ->whereRaw('LOWER(nome) = ?', [strtolower($validated['pasta_codigo'])])
                ->first();
            $pastaId = $pasta?->id;
        }

        $bytes = base64_decode($validated['arquivo_base64'], true);
        if ($bytes === false || strlen($bytes) < 1) {
            return response()->json(['erro' => 'arquivo_base64 inválido ou vazio.'], 422);
        }

        try {
            DB::beginTransaction();

            $autor = $this->usuarioDoSistema($sistema, $ug->id);

            // Idempotência: mesmo (sistema, numero) → nova versão no documento existente
            $documento = Documento::where('sistema_origem', $sistema->codigo)
                ->where('numero_externo', $validated['numero'])
                ->where('ug_id', $ug->id)
                ->first();

            $ext  = strtolower($validated['extensao'] ?? pathinfo($validated['nome'], PATHINFO_EXTENSION) ?: 'bin');
            $novo = ! $documento;

            if ($novo) {
                $documento = Documento::create([
                    'ug_id'              => $ug->id,
                    'nome'               => $validated['nome'],
                    'descricao'          => $validated['descricao'] ?? null,
                    'tipo_documental_id' => $tipoDoc->id,
                    'pasta_id'           => $pastaId,
                    'versao_atual'       => 1,
                    'tamanho'            => strlen($bytes),
                    'mime_type'          => $validated['mime_type'],
                    'autor_id'           => $autor->id,
                    'status'             => 'arquivado',
                    'classificacao'      => $validated['classificacao'] ?? 'restrito',
                    'sistema_origem'     => $sistema->codigo,
                    'numero_externo'     => $validated['numero'],
                    'metadados_externos' => $validated['metadados'] ?? null,
                ]);
                $versaoNum = 1;
            } else {
                $versaoNum = ((int) $documento->versao_atual) + 1;
            }

            $filename = 'arquivo-' . $sistema->codigo . '-' . str_replace(['/', '\\'], '-', $validated['numero']) . '-v' . $versaoNum . '.' . $ext;
            $path = \App\Tenant\TenantStorage::pasta('documentos') . '/' . date('Y/m') . '/' . uniqid() . '-' . $filename;
            Storage::disk('documentos')->put($path, $bytes);

            Versao::create([
                'documento_id' => $documento->id,
                'versao'       => $versaoNum,
                'arquivo_path' => $path,
                'tamanho'      => strlen($bytes),
                'hash_sha256'  => hash('sha256', $bytes),
                'autor_id'     => $autor->id,
                'comentario'   => $novo ? "Arquivado via API ({$sistema->nome})" : "Nova versao via API ({$sistema->nome})",
            ]);

            if (! $novo) {
                $documento->update([
                    'versao_atual'       => $versaoNum,
                    'tamanho'            => strlen($bytes),
                    'mime_type'          => $validated['mime_type'],
                    'nome'               => $validated['nome'],
                    'metadados_externos' => $validated['metadados'] ?? $documento->metadados_externos,
                ]);
            }

            DB::commit();

            return response()->json([
                'id'             => $documento->id,
                'numero_externo' => $documento->numero_externo,
                'sistema_origem' => $documento->sistema_origem,
                'versao_atual'   => $versaoNum,
                'mime_type'      => $documento->mime_type,
                'url_visualizacao' => url("/documentos/{$documento->id}"),
                'criado_em'      => $documento->created_at->toIso8601String(),
            ], $novo ? 201 : 200);
        } catch (\Throwable $e) {
            DB::rollBack();
            return response()->json(['erro' => 'Falha ao arquivar arquivo.', 'detalhe' => $e->getMessage()], 500);
        }
    }

    /**
     * Devolve os bytes da versão atual de um arquivo arquivado — para o sistema
     * externo exibir a imagem via proxy (sem sessão no GPE Docs). Escopado ao
     * próprio sistema chamador (não lê documento de outro sistema).
     *
     * GET /api/integracoes/arquivos/{id}/conteudo
     */
    public function conteudo(Request $request, int $id)
    {
        /** @var SistemaIntegrado $sistema */
        $sistema = $request->attributes->get('sistema_integrado');

        $documento = Documento::where('id', $id)
            ->where('sistema_origem', $sistema->codigo)
            ->first();
        if (! $documento) {
            return response()->json(['erro' => 'Arquivo não encontrado para este sistema.'], 404);
        }

        $versao = Versao::where('documento_id', $documento->id)
            ->orderByDesc('versao')->first();
        if (! $versao || ! Storage::disk('documentos')->exists($versao->arquivo_path)) {
            return response()->json(['erro' => 'Conteúdo indisponível.'], 404);
        }

        return Storage::disk('documentos')->response($versao->arquivo_path, null, [
            'Content-Type'  => $documento->mime_type ?: 'application/octet-stream',
            'Cache-Control' => 'private, max-age=60',
        ]);
    }

    /**
     * UG da chamada: pelo `ug_codigo` ou, sem ele, pela gestora do GPE2 (`gestora_id` =
     * ugs.legado_orgao_id, ADR-0033 do portal). Sem UG, a resposta 422.
     */
    private function ugDaChamada(array $validated): \App\Models\Ug|JsonResponse
    {
        if (! empty($validated['ug_codigo'])) {
            return \App\Models\Ug::where('codigo', $validated['ug_codigo'])->first()
                ?? response()->json(['erro' => "UG não encontrada: {$validated['ug_codigo']}"], 422);
        }

        return \App\Models\Ug::where('legado_orgao_id', $validated['gestora_id'])->orderBy('id')->first()
            ?? response()->json(['erro' => "Nenhuma UG ligada à gestora {$validated['gestora_id']} do GPE2. Importe a UG do GPE2 ou envie ug_codigo."], 422);
    }

    /**
     * Para quem entrou com o token de plataforma do GPE2, o aviso de assinatura vai para o GPE2
     * do município (GPE2_URL_TEMPLATE + a rota de webhook dele), e não para o callback_url do corpo.
     */
    private function avisoDaPlataforma(?string $plataforma): ?string
    {
        if ($plataforma !== 'gpe2') {
            return null;
        }
        $base = str_replace('{municipio}', (string) app(\App\Tenant\TenantContext::class)->subdomain(), (string) config('plataforma.gpe2_url_template'));

        return rtrim($base, '/').config('plataforma.gpe2_webhook');
    }

    /**
     * Documento do sistema de origem pelo número externo. O número volta a ser usado
     * depois de um cancelamento, então pode haver mais de um: vale o não cancelado
     * mais recente (antes o first() pegava o primeiro, quase sempre o cancelado).
     */
    private function documentoDoSistema(SistemaIntegrado $sistema, string $numeroExterno, array $with = []): ?Documento
    {
        return Documento::with($with)
            ->where('sistema_origem', $sistema->codigo)
            ->where('numero_externo', $numeroExterno)
            ->orderByRaw("case when status = 'cancelado' then 1 else 0 end")
            ->orderByDesc('id')
            ->first();
    }

    /** Usuário-sistema (tipo externo) que consta como autor dos arquivos de uma integração. */
    private function usuarioDoSistema(SistemaIntegrado $sistema, int $ugId): User
    {
        $email = 'sistema-' . strtolower($sistema->codigo) . '@externo.local';

        return User::firstOrCreate(
            ['email' => $email],
            [
                'name'     => 'Sistema ' . $sistema->nome,
                'cpf'      => null,
                'password' => bcrypt(Str::random(32)),
                'tipo'     => 'externo',
                'ug_id'    => $ugId,
            ],
        );
    }
}
