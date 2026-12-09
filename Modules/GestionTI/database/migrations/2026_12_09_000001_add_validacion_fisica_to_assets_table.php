<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Validación física de la ficha técnica del activo (procesador, RAM, almacenamiento,
 * tipo de disco y sistema operativo): quién revisó el equipo en sitio y cuándo.
 *
 * Mientras exista esta marca, la importación del Excel ya no pisa esos 5 campos
 * del activo (lo capturado en el portal manda sobre el Excel histórico). No es
 * lo mismo que `asset_compliances.fecha_validacion` / `validado_por_id`, que son
 * el dato histórico "Fecha de validación / Validado por" que trae el Excel.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('assets', function (Blueprint $table) {
            $table->timestamp('validacion_fisica_at')->nullable()->after('tipo_disco_id')->index();
            $table->foreignId('validacion_fisica_por_user_id')->nullable()->after('validacion_fisica_at')
                ->constrained('users')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('assets', function (Blueprint $table) {
            $table->dropConstrainedForeignId('validacion_fisica_por_user_id');
            $table->dropColumn('validacion_fisica_at');
        });
    }
};
