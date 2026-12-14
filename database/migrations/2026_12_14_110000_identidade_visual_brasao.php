<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Brasão do município na identidade visual: o brasão é do município (lei municipal), não de uma
 * UG. Vazio, vale o de uma UG (brasao_ug_id ou a primeira com brasão), como antes.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('ged_identidade_visual', function (Blueprint $t) {
            $t->string('brasao_path', 500)->nullable()->after('cor_primaria');
        });
    }

    public function down(): void
    {
        Schema::table('ged_identidade_visual', function (Blueprint $t) {
            $t->dropColumn('brasao_path');
        });
    }
};
