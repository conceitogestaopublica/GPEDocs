<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Console\Commands\ImportarEstrutura;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * A UG cadastrada pela tela, sem gestora, é ligada pela importação à gestora de mesmo CNPJ — só
 * quando não há dúvida. Tabela `ugs` mínima em SQLite na memória.
 */
class ImportarEstruturaCnpjTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Schema::create('ugs', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('legado_orgao_id')->nullable();
            $t->string('nome');
            $t->string('cnpj')->nullable();
            $t->string('portal_slug')->nullable();
        });
    }

    private function ligar(object $gestora, array $gestorasPorCnpj): ?string
    {
        $metodo = new \ReflectionMethod(ImportarEstrutura::class, 'ligarUgPorCnpj');

        return $metodo->invoke(app(ImportarEstrutura::class), $gestora, collect($gestorasPorCnpj));
    }

    private function gestora(int $id, string $doc): object
    {
        return (object) ['id' => $id, 'doc' => $doc, 'nome' => 'CAMARA MUNICIPAL'];
    }

    public function test_liga_a_ug_da_tela_de_mesmo_cnpj_e_mantem_o_portal_slug(): void
    {
        $id = DB::table('ugs')->insertGetId(['nome' => 'Câmara', 'cnpj' => '12.345.678/0001-90', 'portal_slug' => 'cmsanto']);

        $aviso = $this->ligar($this->gestora(7, '12345678000190'), ['12345678000190' => 1]);

        $this->assertStringContainsString('ligada à gestora 7', (string) $aviso);
        $this->assertSame(7, (int) DB::table('ugs')->where('id', $id)->value('legado_orgao_id'));
        $this->assertSame('cmsanto', DB::table('ugs')->where('id', $id)->value('portal_slug'));
    }

    public function test_nao_liga_quando_a_gestora_ja_tem_ug(): void
    {
        DB::table('ugs')->insert(['nome' => 'Importada', 'cnpj' => '12345678000190', 'legado_orgao_id' => 7]);
        $manual = DB::table('ugs')->insertGetId(['nome' => 'Manual', 'cnpj' => '12345678000190']);

        $this->assertNull($this->ligar($this->gestora(7, '12345678000190'), ['12345678000190' => 1]));
        $this->assertNull(DB::table('ugs')->where('id', $manual)->value('legado_orgao_id'));
    }

    public function test_nao_liga_com_cnpj_repetido_na_origem_ou_em_duas_ugs(): void
    {
        $a = DB::table('ugs')->insertGetId(['nome' => 'A', 'cnpj' => '12345678000190']);

        $aviso = $this->ligar($this->gestora(7, '12345678000190'), ['12345678000190' => 2]);
        $this->assertStringContainsString('nada foi ligado', (string) $aviso);

        DB::table('ugs')->insert(['nome' => 'B', 'cnpj' => '12.345.678/0001-90']);
        $aviso = $this->ligar($this->gestora(7, '12345678000190'), ['12345678000190' => 1]);
        $this->assertStringContainsString('nada foi ligado', (string) $aviso);
        $this->assertNull(DB::table('ugs')->where('id', $a)->value('legado_orgao_id'));
    }

    public function test_sem_cnpj_valido_ou_sem_ug_correspondente_nao_faz_nada(): void
    {
        DB::table('ugs')->insert(['nome' => 'Outra', 'cnpj' => '99999999000199']);

        $this->assertNull($this->ligar($this->gestora(7, ''), []));
        $this->assertNull($this->ligar($this->gestora(7, '12345678000190'), ['12345678000190' => 1]));
    }
}
