<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Services\Importacao\EscolhaInvalidaException;
use App\Services\Importacao\UgsDoGpe2;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * "Importar do GPE2" na lista de UGs: só as gestoras marcadas; cada uma vira UG nova ou substitui
 * a UG escolhida, só do mesmo tipo.
 * Origem (gestoras do GPE2) e destino (`ugs`) mínimos em SQLite na memória.
 */
class ImportarUgsDoGpe2Test extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Config::set('database.connections.origem_teste', ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']);
        $o = Schema::connection('origem_teste');
        $o->create('gestora_tipo', fn (Blueprint $t) => [$t->id(), $t->string('categoria')]);
        $o->create('municipio', fn (Blueprint $t) => [$t->id(), $t->string('nome'), $t->string('uf_id')]);
        $o->create('bairro', fn (Blueprint $t) => [$t->id(), $t->string('nome'), $t->integer('municipio_id')]);
        $o->create('logradouro', fn (Blueprint $t) => [$t->id(), $t->string('nome'), $t->string('cep')->nullable(), $t->integer('bairro_id')]);
        $o->create('pessoa', fn (Blueprint $t) => [$t->id(), $t->string('nome'), $t->string('doc')->nullable(), $t->string('email')->nullable(),
            $t->string('numero_lograd')->nullable(), $t->string('comple_lograd')->nullable(), $t->integer('logradouro_id')->nullable()]);
        $o->create('gestora', fn (Blueprint $t) => [$t->id(), $t->string('codigo_tce')->nullable(), $t->date('dt_encerramento')->nullable(),
            $t->integer('pessoa_id'), $t->integer('tipo_id')->nullable()]);

        $origem = DB::connection('origem_teste');
        $origem->table('gestora_tipo')->insert([['id' => 1, 'categoria' => 'prefeitura'], ['id' => 2, 'categoria' => 'camara']]);
        $origem->table('pessoa')->insert([
            ['id' => 1, 'nome' => 'PREFEITURA MUNICIPAL', 'doc' => '11111111000111', 'email' => 'pm@example.com'],
            ['id' => 2, 'nome' => 'CAMARA MUNICIPAL', 'doc' => '22222222000122', 'email' => null],
        ]);
        $origem->table('gestora')->insert([
            ['id' => 7, 'codigo_tce' => '1', 'pessoa_id' => 1, 'tipo_id' => 1],
            ['id' => 8, 'codigo_tce' => '2', 'pessoa_id' => 2, 'tipo_id' => 2],
        ]);

        Schema::create('ug_tipos', fn (Blueprint $t) => [$t->id(), $t->string('nome'), $t->string('categoria')]);
        DB::table('ug_tipos')->insert([['id' => 1, 'nome' => 'Prefeitura Municipal', 'categoria' => 'prefeitura'], ['id' => 2, 'nome' => 'Câmara Municipal', 'categoria' => 'camara']]);
        Schema::create('ugs', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('legado_orgao_id')->nullable();
            $t->unsignedBigInteger('tipo_id')->default(1);
            $t->string('codigo')->unique();
            $t->string('nome');
            $t->string('cnpj')->nullable();
            $t->unsignedBigInteger('logradouro_id')->nullable();
            $t->string('numero')->nullable();
            $t->string('complemento')->nullable();
            $t->string('email_institucional')->unique();
            $t->string('nivel_1_label')->nullable();
            $t->string('nivel_2_label')->nullable();
            $t->string('nivel_3_label')->nullable();
            $t->boolean('ativo')->default(true);
            $t->text('observacoes')->nullable();
            $t->string('portal_slug')->nullable();
            $t->timestamps();
        });
    }

    private function importacao(): UgsDoGpe2
    {
        return new UgsDoGpe2(DB::connection('origem_teste'), 'gpe2_teste');
    }

    /** UG cadastrada pela tela, sem CNPJ (Santo Antônio): só a escolha na tela a liga. */
    private function ugDaTela(string $codigo, string $email, string $slug, int $tipo = 1): int
    {
        return DB::table('ugs')->insertGetId(['codigo' => $codigo, 'tipo_id' => $tipo, 'nome' => 'Santo Antonio do Amparo', 'email_institucional' => $email,
            'nivel_1_label' => 'Secretaria', 'nivel_2_label' => 'Diretoria', 'nivel_3_label' => 'Setor', 'portal_slug' => $slug]);
    }

    public function test_liga_a_ug_escolhida_e_atualiza_so_o_que_vem_do_gpe2(): void
    {
        $camara = $this->ugDaTela('02', 'camara@example.com', 'cmsanto-test', tipo: 2);

        $r = $this->importacao()->importar([8 => $camara]);

        $this->assertSame([8 => $camara], $r['mapa']);
        $ug = DB::table('ugs')->find($camara);
        $this->assertSame(8, (int) $ug->legado_orgao_id);
        $this->assertSame('CAMARA MUNICIPAL', $ug->nome);
        $this->assertSame('22.222.222/0001-22', $ug->cnpj);
        $this->assertSame(2, (int) $ug->tipo_id);
        // O que é do GPE Docs fica: código, e-mail (a origem não tem), níveis e endereço no portal.
        $this->assertSame('02', $ug->codigo);
        $this->assertSame('camara@example.com', $ug->email_institucional);
        $this->assertSame('Secretaria', $ug->nivel_1_label);
        $this->assertSame('cmsanto-test', $ug->portal_slug);
        // A gestora não marcada não entra.
        $this->assertNull(DB::table('ugs')->where('legado_orgao_id', 7)->first());
    }

    public function test_sem_ug_escolhida_cria_uma_ug_nova(): void
    {
        $r = $this->importacao()->importar([7 => null]);

        $ug = DB::table('ugs')->find($r['mapa'][7]);
        $this->assertSame('UG-001', $ug->codigo);
        $this->assertSame('pm@example.com', $ug->email_institucional);
        $this->assertSame('Órgão', $ug->nivel_1_label);
        $this->assertSame(1, (int) $ug->tipo_id);
    }

    public function test_reimportar_atualiza_a_ug_ja_ligada_sem_duplicar(): void
    {
        $this->importacao()->importar([7 => null]);
        $this->importacao()->importar([7 => null]);

        $this->assertSame(1, DB::table('ugs')->where('legado_orgao_id', 7)->count());
    }

    public function test_previa_sugere_a_ug_de_mesmo_cnpj_e_mostra_a_ja_ligada(): void
    {
        $pm = $this->ugDaTela('01', 'pm-tela@example.com', 'pmsanto-test');
        DB::table('ugs')->where('id', $pm)->update(['cnpj' => '11.111.111/0001-11']);

        $previa = $this->importacao()->previa();
        $porId = collect($previa['gestoras'])->keyBy('id');
        $this->assertSame($pm, $porId[7]['ug_sugerida']);
        $this->assertSame('Câmara Municipal', $porId[8]['tipo']);
        $this->assertNull($porId[8]['ug_sugerida']);
        $this->assertSame([$pm], array_column($previa['ugs_sem_gestora'], 'id'));

        $this->importacao()->importar([7 => $pm]);
        $porId = collect($this->importacao()->previa()['gestoras'])->keyBy('id');
        $this->assertSame($pm, $porId[7]['ug_ligada']['id']);
    }

    public function test_so_substitui_ug_do_mesmo_tipo(): void
    {
        // A UG da Câmara cadastrada pela tela ficou com o tipo padrão (Prefeitura).
        $ug = $this->ugDaTela('02', 'camara@example.com', 'cmsanto-test', tipo: 1);

        try {
            $this->importacao()->importar([8 => $ug]);
            $this->fail('Deveria recusar UG de outro tipo.');
        } catch (EscolhaInvalidaException $e) {
            $this->assertStringContainsString('mesmo tipo', $e->getMessage());
        }
        $this->assertNull(DB::table('ugs')->where('id', $ug)->value('legado_orgao_id'));
    }

    public function test_previa_nao_sugere_ug_de_mesmo_cnpj_e_outro_tipo(): void
    {
        $ug = $this->ugDaTela('02', 'camara@example.com', 'cmsanto-test', tipo: 1);
        DB::table('ugs')->where('id', $ug)->update(['cnpj' => '22222222000122']);

        $previa = $this->importacao()->previa();
        $camara = collect($previa['gestoras'])->firstWhere('id', 8);
        $this->assertNull($camara['ug_sugerida']);
        $this->assertSame(2, $camara['tipo_id']);
        $this->assertSame(1, $previa['ugs_sem_gestora'][0]['tipo_id']);
    }
}
