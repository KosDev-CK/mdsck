<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Permiso por validador para "Quitar validación" en Validación de Activos: por
 * defecto ningún validador puede (solo el rol Administrador); se concede desde el
 * catálogo Validador.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('validadores', function (Blueprint $table) {
            $table->boolean('puede_quitar_validacion')->default(false)->after('lugar_entrega_id');
        });
    }

    public function down(): void
    {
        Schema::table('validadores', function (Blueprint $table) {
            $table->dropColumn('puede_quitar_validacion');
        });
    }
};
