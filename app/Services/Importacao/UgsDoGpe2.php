<?php

declare(strict_types=1);

namespace App\Services\Importacao;

use App\Models\Logradouro;
use App\Models\Tenant;
use Illuminate\Database\Connection;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;

/**
 * UGs do tenant a partir das gestoras do GPE2 (ou do GPD legado, mesmo modelo de tabelas): cria a
 * UG de cada gestora ou atualiza a que já está ligada a ela (`ugs.legado_orgao_id`), com nome, CNPJ,
 * endereço e tipo. Usada pelo `docs:importar-estrutura` (todas as gestoras) e pelo botão "Importar
 * do GPE2" do cadastro de UG (as gestoras marcadas, cada uma ligada à UG escolhida).
 *
 * Roda com o tenant do GPE Docs já ativo (as UGs são do banco dele).
 */
final class UgsDoGpe2
{
    private const NIVEIS = ['Órgão', 'Unidade', 'Departamento'];

    /** Conexão montada para o banco do GPE2 do município (botão da tela). */
    private const CONEXAO = 'gpe2_do_municipio';

    /** Gestoras da origem, lidas uma vez. */
    private ?Collection $gestoras = null;

    public function __construct(private readonly Connection $origem, private readonly string $origemNome) {}

    /**
     * O banco do GPE2 do município do tenant: o tenant do GPE2 com o mesmo subdomínio no landlord
     * compartilhado (o município tem o mesmo subdomínio nas duas plataformas).
     *
     * @throws OrigemIndisponivelException
     */
    public static function doMunicipio(Tenant $docs): self
    {
        $candidatos = Tenant::withoutGlobalScope('gpedocs')
            ->where('subdomain', $docs->subdomain)
            ->whereNotIn('domain', Tenant::dominiosBase())
            ->where('active', true)
            ->orderBy('id')
            ->get();
        if ($candidatos->isEmpty()) {
            throw new OrigemIndisponivelException("O município \"{$docs->subdomain}\" não foi encontrado no GPE2.");
        }

        foreach ($candidatos as $gpe2) {
            Config::set('database.connections.'.self::CONEXAO, [
                'driver' => $gpe2->driver ?: 'pgsql', 'host' => $gpe2->db_host, 'port' => $gpe2->db_port,
                'database' => $gpe2->db_name, 'username' => $gpe2->db_username, 'password' => $gpe2->db_password,
                'charset' => $gpe2->driver === 'pgsql' || ! $gpe2->driver ? 'utf8' : 'utf8mb4',
                'search_path' => 'public', 'prefix' => '',
            ]);
            DB::purge(self::CONEXAO);
            try {
                $conexao = DB::connection(self::CONEXAO);
                if ($conexao->getSchemaBuilder()->hasTable('gestora')) {
                    return new self($conexao, (string) $gpe2->db_name);
                }
            } catch (\Throwable $e) {
                report($e);
            }
        }

        throw new OrigemIndisponivelException('Não foi possível ler as gestoras do GPE2 deste município. Tente mais tarde ou procure o suporte.');
    }

    /** @return Collection<int, object> gestoras da origem, por código do TCE */
    public function gestoras(): Collection
    {
        return $this->gestoras ??= $this->origem->table('gestora as g')
            ->join('pessoa as p', 'p.id', '=', 'g.pessoa_id')
            ->leftJoin('logradouro as l', 'l.id', '=', 'p.logradouro_id')
            ->leftJoin('bairro as b', 'b.id', '=', 'l.bairro_id')
            ->leftJoin('municipio as m', 'm.id', '=', 'b.municipio_id')
            ->orderBy('g.codigo_tce')
            ->orderBy('g.id')
            // Tipo da gestora (prefeitura, camara…): `gestora_tipo.categoria` do GPE2. Base antiga sem a
            // coluna: a UG fica sem tipo (preenchido na tela).
            ->when($this->origem->getSchemaBuilder()->hasColumn('gestora_tipo', 'categoria'), fn ($q) => $q
                ->leftJoin('gestora_tipo as gt', 'gt.id', '=', 'g.tipo_id')
                ->addSelect('gt.categoria'))
            ->addSelect(['g.id', 'g.codigo_tce', 'g.dt_encerramento', 'p.nome', 'p.doc', 'p.email',
                'p.numero_lograd', 'p.comple_lograd', 'l.nome as logradouro', 'l.cep', 'b.nome as bairro',
                'm.nome as cidade', 'm.uf_id as uf'])
            ->get();
    }

    /**
     * O que a importação faria com cada gestora, para a tela escolher: a UG já ligada a ela, a UG da
     * tela de mesmo CNPJ e mesmo tipo (sugestão) ou nenhuma (UG nova); e as UGs ainda sem gestora,
     * que a gestora pode substituir quando o tipo é o mesmo.
     *
     * @return array{gestoras: list<array<string,mixed>>, ugs_sem_gestora: list<array{id:int,nome:string,codigo:string,cnpj:?string,tipo_id:int}>}
     */
    public function previa(): array
    {
        $tipos = DB::table('ug_tipos')->get(['id', 'nome', 'categoria'])->keyBy('categoria');
        $porCnpj = $this->gestorasPorCnpj();
        $semGestora = DB::table('ugs')->whereNull('legado_orgao_id')->orderBy('codigo')->get(['id', 'nome', 'codigo', 'cnpj', 'tipo_id']);
        $ligadas = DB::table('ugs')->whereNotNull('legado_orgao_id')->get(['id', 'nome', 'legado_orgao_id'])->keyBy('legado_orgao_id');

        $gestoras = $this->gestoras()->map(function ($g) use ($tipos, $porCnpj, $semGestora, $ligadas) {
            $ligada = $ligadas->get($g->id);
            $tipo = isset($g->categoria) ? $tipos->get($g->categoria) : null;
            $sugerida = $ligada ? null : $this->ugDeMesmoCnpj($g, $porCnpj, $semGestora);
            if ($sugerida && $tipo && (int) $sugerida->tipo_id !== (int) $tipo->id) {
                $sugerida = null;
            }

            return [
                'id'        => (int) $g->id,
                'codigo'    => (string) ($g->codigo_tce ?? $g->id),
                'nome'      => self::texto($g->nome),
                'cnpj'      => self::cnpj($g->doc),
                'tipo'      => $tipo?->nome,
                // Sem tipo (base antiga do GPE2): pode substituir UG de qualquer tipo.
                'tipo_id'   => $tipo ? (int) $tipo->id : null,
                'ativa'     => $this->ativa($g),
                'ug_ligada' => $ligada ? ['id' => (int) $ligada->id, 'nome' => $ligada->nome] : null,
                'ug_sugerida' => $sugerida ? (int) $sugerida->id : null,
            ];
        })->values()->all();

        return [
            'gestoras' => $gestoras,
            'ugs_sem_gestora' => $semGestora->map(fn ($u) => ['id' => (int) $u->id, 'nome' => $u->nome, 'codigo' => $u->codigo, 'cnpj' => $u->cnpj,
                'tipo_id' => (int) $u->tipo_id])->values()->all(),
        ];
    }

    /**
     * Importa as gestoras. Sem $escolhas (comando): todas, e a UG da tela de mesmo CNPJ é ligada
     * sozinha quando não há dúvida. Com $escolhas (tela): só as marcadas, cada uma ligada à UG
     * escolhida (gestora_id => ug_id; null = UG nova) — a escolha da pessoa vale sobre o CNPJ.
     *
     * @param  array<int,int|null>|null  $escolhas
     * @return array{mapa: array<int,int>, avisos: list<string>} gestora_id → ug_id, e avisos
     */
    public function importar(?array $escolhas = null): array
    {
        $gestoras = $this->gestoras();

        // O código do TCE NÃO é único: fundos municipais costumam prestar contas
        // junto com a Prefeitura e repetem o código dela (Taquaraçu: Prefeitura e
        // 4 fundos com codigo_tce=2). A gestora de menor id com aquele código
        // fica com "UG-002"; as demais, "UG-002-{id}" — `ugs.codigo` é único.
        // Calculado sobre TODAS as gestoras: importar só algumas não muda o código de nenhuma.
        $primeiraDoCodigo = [];
        foreach ($gestoras as $g) {
            $tce = (string) ($g->codigo_tce ?? $g->id);
            $primeiraDoCodigo[$tce] = min($primeiraDoCodigo[$tce] ?? PHP_INT_MAX, (int) $g->id);
        }

        $porCnpj = $this->gestorasPorCnpj();
        $tiposPorCategoria = DB::table('ug_tipos')->pluck('id', 'categoria')->all();

        $mapa = [];
        $avisos = [];
        foreach ($gestoras as $g) {
            if ($escolhas !== null && ! array_key_exists((int) $g->id, $escolhas)) {
                continue;
            }
            $aviso = $escolhas === null ? $this->ligarUgPorCnpj($g, $porCnpj)
                : $this->ligarUgEscolhida($g, $escolhas[(int) $g->id], $tiposPorCategoria);
            if ($aviso) {
                $avisos[] = $aviso;
            }
            $mapa[(int) $g->id] = $this->gravarUg($g, $primeiraDoCodigo, $tiposPorCategoria);
        }

        return ['mapa' => $mapa, 'avisos' => $avisos];
    }

    /** Cria a UG da gestora ou atualiza a já ligada a ela; devolve o id da UG. */
    private function gravarUg(object $g, array $primeiraDoCodigo, array $tiposPorCategoria): int
    {
        $tce = (string) ($g->codigo_tce ?? $g->id);
        $codigo = str_pad($tce, 3, '0', STR_PAD_LEFT)
            . ($primeiraDoCodigo[$tce] === (int) $g->id ? '' : '-' . $g->id);

        // E-mail também é único: o mesmo e-mail em duas gestoras (fundo que
        // usa o da Prefeitura) fica só na primeira; a outra recebe o marcador.
        $email = filter_var(trim((string) $g->email), FILTER_VALIDATE_EMAIL)
            ? mb_strtolower(trim($g->email))
            : null;
        if ($email && DB::table('ugs')->where('email_institucional', $email)
            ->where(fn ($q) => $q->whereNull('legado_orgao_id')->orWhere('legado_orgao_id', '<>', $g->id))
            ->exists()) {
            $email = null;
        }

        $logradouro = Logradouro::resolverFromFlat([
            'logradouro' => self::texto($g->logradouro),
            'bairro'     => mb_convert_case(self::texto($g->bairro), MB_CASE_TITLE),
            'cidade'     => self::texto($g->cidade),
            'uf'         => $g->uf,
            'cep'        => $g->cep,
        ]);
        $complemento = preg_match('/^\**$/', (string) $g->comple_lograd) ? null : self::texto($g->comple_lograd);

        $dados = [
            'nome'        => self::texto($g->nome),
            'cnpj'        => self::cnpj($g->doc),
            'logradouro_id' => $logradouro?->id,
            'numero'      => $g->numero_lograd ? self::texto($g->numero_lograd) : null,
            'complemento' => $complemento,
            'ativo'       => $this->ativa($g),
            'observacoes' => "Importada de {$this->origemNome} — gestora_id={$g->id}, codigo_tce={$g->codigo_tce}",
            'updated_at'  => now(),
        ];
        // Tipo da UG pela categoria do tipo da gestora no GPE2; sem ela, a UG nova fica com o
        // padrão (Prefeitura) e a que já existe mantém o seu.
        if (isset($g->categoria, $tiposPorCategoria[$g->categoria])) {
            $dados['tipo_id'] = $tiposPorCategoria[$g->categoria];
        }

        $existente = DB::table('ugs')->where('legado_orgao_id', $g->id)->first(['id', 'email_institucional']);
        if ($existente) {
            // O código, o e-mail e os níveis do organograma são cuidados no GPE Docs: a UG ligada à
            // mão mantém o código dela, a origem sem e-mail não apaga o da UG e os níveis não voltam
            // ao padrão.
            if ($email) {
                $dados['email_institucional'] = $email;
            }
            DB::table('ugs')->where('id', $existente->id)->update($dados);

            return (int) $existente->id;
        }

        return (int) DB::table('ugs')->insertGetId($dados + [
            'legado_orgao_id'     => $g->id,
            'codigo'              => 'UG-' . $codigo,
            // Único e obrigatório: sem e-mail na origem vira marcador .invalid (domínio
            // reservado, nunca entrega) para ser corrigido no cadastro da UG.
            'email_institucional' => $email ?? 'ug-' . $codigo . '@email-nao-informado.invalid',
            'nivel_1_label'       => self::NIVEIS[0],
            'nivel_2_label'       => self::NIVEIS[1],
            'nivel_3_label'       => self::NIVEIS[2],
            'created_at'          => now(),
        ]);
    }

    /**
     * Liga à gestora a UG cadastrada pela tela (sem `legado_orgao_id`) que tem o mesmo CNPJ, para a
     * importação atualizar essa UG em vez de criar outra igual. Só liga quando não há dúvida: a
     * gestora ainda não tem UG, o CNPJ é só dela na origem e uma única UG sem gestora tem esse CNPJ.
     * O `portal_slug` e o resto do que a importação não grava continuam como estavam.
     *
     * @param  Collection<string,int>  $gestorasPorCnpj
     * @return string|null mensagem para o operador (ligada ou ambígua); null quando não há o que fazer
     */
    public function ligarUgPorCnpj(object $g, Collection $gestorasPorCnpj): ?string
    {
        $cnpj = preg_replace('/\D/', '', (string) $g->doc);
        if (strlen($cnpj) !== 14 || DB::table('ugs')->where('legado_orgao_id', $g->id)->exists()) {
            return null;
        }

        $candidatas = $this->ugsSemGestoraComCnpj($cnpj);
        if ($candidatas->isEmpty()) {
            return null;
        }

        $nome = self::texto($g->nome);
        if ($candidatas->count() > 1 || ($gestorasPorCnpj[$cnpj] ?? 0) > 1) {
            return "CNPJ " . self::cnpj($cnpj) . " de \"{$nome}\" aparece em mais de uma UG ou gestora: nada foi ligado, "
                .'a importação cria uma UG nova. Confira as UGs em Configurações › Unidades Gestoras.';
        }

        $ug = $candidatas->first();
        DB::table('ugs')->where('id', $ug->id)->update(['legado_orgao_id' => $g->id]);

        return "UG \"{$ug->nome}\" (cadastrada pela tela) ligada à gestora {$g->id} pelo CNPJ.";
    }

    /**
     * A gestora substitui a UG escolhida na tela: a UG passa a ser dela e é atualizada com os dados do
     * GPE2. Só UG ainda sem gestora e do mesmo tipo da gestora (Câmara com Câmara).
     *
     * @throws EscolhaInvalidaException
     */
    private function ligarUgEscolhida(object $g, ?int $ugId, array $tiposPorCategoria): ?string
    {
        if (! $ugId || DB::table('ugs')->where('legado_orgao_id', $g->id)->exists()) {
            return null;
        }
        $nome = self::texto($g->nome);
        $ug = DB::table('ugs')->where('id', $ugId)->first(['id', 'nome', 'tipo_id', 'legado_orgao_id']);
        if (! $ug || $ug->legado_orgao_id !== null) {
            throw new EscolhaInvalidaException("A UG escolhida para \"{$nome}\" já é de outra gestora. Abra a importação de novo.");
        }
        $tipo = isset($g->categoria) ? ($tiposPorCategoria[$g->categoria] ?? null) : null;
        if ($tipo && (int) $tipo !== (int) $ug->tipo_id) {
            throw new EscolhaInvalidaException("\"{$nome}\" só pode substituir uma UG do mesmo tipo; \"{$ug->nome}\" é de outro tipo.");
        }
        DB::table('ugs')->where('id', $ug->id)->update(['legado_orgao_id' => $g->id]);

        return "UG \"{$ug->nome}\" substituída pela gestora \"{$nome}\".";
    }

    /** A sugestão da tela: a mesma regra do comando (CNPJ exclusivo dos dois lados). */
    private function ugDeMesmoCnpj(object $g, Collection $porCnpj, Collection $semGestora): ?object
    {
        $cnpj = preg_replace('/\D/', '', (string) $g->doc);
        if (strlen($cnpj) !== 14 || ($porCnpj[$cnpj] ?? 0) > 1) {
            return null;
        }
        $iguais = $semGestora->filter(fn ($u) => preg_replace('/\D/', '', (string) $u->cnpj) === $cnpj);

        return $iguais->count() === 1 ? $iguais->first() : null;
    }

    private function ugsSemGestoraComCnpj(string $cnpj): Collection
    {
        return DB::table('ugs')->whereNull('legado_orgao_id')->whereNotNull('cnpj')->get(['id', 'nome', 'cnpj'])
            ->filter(fn ($ug) => preg_replace('/\D/', '', (string) $ug->cnpj) === $cnpj);
    }

    /** Quantas gestoras de origem têm cada CNPJ: só a que tem um CNPJ exclusivo é ligada pelo CNPJ. */
    private function gestorasPorCnpj(): Collection
    {
        return $this->gestoras()->countBy(fn ($g) => preg_replace('/\D/', '', (string) $g->doc));
    }

    private function ativa(object $g): bool
    {
        return $g->dt_encerramento === null || strtotime((string) $g->dt_encerramento) >= time();
    }

    /** Texto da origem em UTF-8 (o GPD legado tem colunas em ISO-8859-1). */
    public static function texto(?string $s): string
    {
        $s = (string) $s;
        if ($s !== '' && ! mb_check_encoding($s, 'UTF-8')) {
            $s = mb_convert_encoding($s, 'UTF-8', 'ISO-8859-1');
        }

        return trim($s);
    }

    public static function cnpj(?string $doc): ?string
    {
        $d = preg_replace('/\D/', '', (string) $doc);

        return strlen($d) === 14
            ? sprintf('%s.%s.%s/%s-%s', substr($d, 0, 2), substr($d, 2, 3), substr($d, 5, 3), substr($d, 8, 4), substr($d, 12, 2))
            : null;
    }
}
