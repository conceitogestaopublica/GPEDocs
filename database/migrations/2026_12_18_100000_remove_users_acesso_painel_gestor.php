<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * O perfil de gestão do app deixou de sair do GPE Docs: o portal pergunta ao GPE2 no login
 * (ADR-0034 do portal). A marca manual de vice e secretários perde o uso.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('users', 'acesso_painel_gestor')) {
            Schema::table('users', fn (Blueprint $t) => $t->dropColumn('acesso_painel_gestor'));
        }
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $t) {
            $t->boolean('acesso_painel_gestor')->default(false);
        });
    }
};
