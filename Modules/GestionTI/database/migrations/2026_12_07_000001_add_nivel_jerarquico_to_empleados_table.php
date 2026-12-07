<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Nivel jerárquico del empleado (director ejecutivo / director / jefe o
 * gerente) para la reportería por puesto directivo. Es un atributo del propio
 * empleado — los directores y gerentes también reciben equipos —, no un
 * catálogo aparte. Se llena desde la importación del Excel y se puede editar
 * en la pantalla de Empleados; nulo = colaborador sin nivel directivo.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('empleados', function (Blueprint $table) {
            $table->string('nivel_jerarquico', 30)->nullable()->after('numero_empleado')->index();
        });
    }

    public function down(): void
    {
        Schema::table('empleados', function (Blueprint $table) {
            $table->dropColumn('nivel_jerarquico');
        });
    }
};
