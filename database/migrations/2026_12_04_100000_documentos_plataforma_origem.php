<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * `ged_documentos.plataforma_origem` — a plataforma (iss do token de plataforma, ADR-0033 do
 * portal) que mandou o documento: hoje só `gpe2`. Com ela, o aviso de assinatura vai assinado
 * com a chave do GPE Docs; sem ela (Sistema Integrado), com o HMAC de sempre.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('ged_documentos', 'plataforma_origem')) {
            Schema::table('ged_documentos', function (Blueprint $t) {
                $t->string('plataforma_origem', 20)->nullable();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('ged_documentos', 'plataforma_origem')) {
            Schema::table('ged_documentos', function (Blueprint $t) {
                $t->dropColumn('plataforma_origem');
            });
        }
    }
};
