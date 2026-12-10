<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Bitácora de la pantalla "Validación de Activos": una fila por cada cambio o
 * validación de un activo, con el usuario que la hizo y qué cambió.
 *
 * El nombre del usuario y del validador se guardan también como texto (copia al
 * momento del evento) y los cambios con el nombre legible del valor, para que la
 * bitácora siga siendo legible aunque después se renombre, fusione o borre un
 * valor de catálogo o un usuario.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('asset_validation_logs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('asset_id')->constrained('assets')->cascadeOnDelete();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('usuario_nombre')->nullable();
            $table->foreignId('validador_id')->nullable()->constrained('validadores')->nullOnDelete();
            $table->string('validador_nombre')->nullable();
            $table->string('accion', 30)->index();
            $table->boolean('validacion_fisica')->default(false);
            $table->json('cambios')->nullable();
            $table->timestamps();

            $table->index(['asset_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('asset_validation_logs');
    }
};
