<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Tipos de UG, pré-criados como os tipos de gestora do GPD/GPE2 (`gestora_tipo`): a `categoria` é a mesma
 * do GPE2 e é por ela que a importação liga os dois. `ugs.tipo_id` é obrigatório, com a Prefeitura de
 * padrão. O portal tira do tipo o título da unidade ("Câmara Municipal").
 */
return new class extends Migration
{
    /** id => [nome, categoria]. O 1 (Prefeitura) é o padrão de `ugs.tipo_id`. */
    private const TIPOS = [
        1 => ['Prefeitura Municipal', 'prefeitura'],
        2 => ['Câmara Municipal', 'camara'],
        3 => ['Autarquia', 'autarquia'],
        4 => ['Fundação', 'fundacao'],
        5 => ['RPPS', 'rpps'],
        6 => ['Empresa Pública/Economia Mista', 'mista'],
    ];

    public function up(): void
    {
        if (! Schema::hasTable('ug_tipos')) {
            Schema::create('ug_tipos', function (Blueprint $t) {
                $t->smallIncrements('id');
                $t->string('nome', 100);
                $t->string('categoria', 20)->unique();
                $t->timestamps();
            });
            foreach (self::TIPOS as $id => [$nome, $categoria]) {
                DB::table('ug_tipos')->insert(['id' => $id, 'nome' => $nome, 'categoria' => $categoria, 'created_at' => now(), 'updated_at' => now()]);
            }
            if (DB::getDriverName() === 'pgsql') {
                DB::statement("SELECT setval(pg_get_serial_sequence('ug_tipos', 'id'), (SELECT max(id) FROM ug_tipos))");
            }
        }

        if (! Schema::hasColumn('ugs', 'tipo_id')) {
            Schema::table('ugs', function (Blueprint $t) {
                $t->unsignedSmallInteger('tipo_id')->default(1);
                $t->foreign('tipo_id')->references('id')->on('ug_tipos');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('ugs', 'tipo_id')) {
            Schema::table('ugs', function (Blueprint $t) {
                $t->dropForeign(['tipo_id']);
                $t->dropColumn('tipo_id');
            });
        }
        Schema::dropIfExists('ug_tipos');
    }
};
