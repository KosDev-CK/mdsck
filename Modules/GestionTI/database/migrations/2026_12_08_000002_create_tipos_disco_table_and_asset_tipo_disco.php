<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Catálogo "Tipo de Disco" (SSD / NVMe / Mecánico) y `assets.tipo_disco_id`.
 *
 * Los valores base se insertan aquí (no en un seeder) para que existan también
 * en producción, donde los seeders no corren solos. Para los activos que ya
 * están, el tipo se deduce del texto del Almacenamiento cuando lo dice
 * ("256 Gb SSD" → SSD, "512 NVMe" → NVMe); si el texto es solo capacidad
 * ("500 Gb") NO se adivina: queda vacío para asignarlo al validar el equipo.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('tipos_disco', function (Blueprint $table) {
            $table->id();
            $table->string('nombre')->unique();
            $table->boolean('activo')->default(true);
            $table->timestamps();
        });

        foreach (['SSD', 'NVMe', 'Mecánico (HDD)'] as $nombre) {
            DB::table('tipos_disco')->insert(['nombre' => $nombre, 'activo' => true, 'created_at' => now(), 'updated_at' => now()]);
        }

        Schema::table('assets', function (Blueprint $table) {
            $table->foreignId('tipo_disco_id')->nullable()->after('almacenamiento_id')
                ->constrained('tipos_disco')->nullOnDelete();
        });

        $this->deducirTipoDeLosExistentes();
    }

    public function down(): void
    {
        Schema::table('assets', function (Blueprint $table) {
            $table->dropConstrainedForeignId('tipo_disco_id');
        });

        Schema::dropIfExists('tipos_disco');
    }

    private function deducirTipoDeLosExistentes(): void
    {
        $ids = DB::table('tipos_disco')->pluck('id', 'nombre');

        DB::table('almacenamientos')->get(['id', 'nombre'])->each(function ($almacenamiento) use ($ids) {
            $texto = mb_strtolower(strtr((string) $almacenamiento->nombre, ['á' => 'a', 'é' => 'e', 'í' => 'i', 'ó' => 'o', 'ú' => 'u', 'Á' => 'a', 'É' => 'e', 'Í' => 'i', 'Ó' => 'o', 'Ú' => 'u']));

            $tipo = match (true) {
                (bool) preg_match('/nvme|m\.2/', $texto) => 'NVMe',
                (bool) preg_match('/ssd|solido/', $texto) => 'SSD',
                (bool) preg_match('/\bhdd\b|mecanic|\bhd\b/', $texto) => 'Mecánico (HDD)',
                default => null,
            };

            if ($tipo !== null && isset($ids[$tipo])) {
                DB::table('assets')->where('almacenamiento_id', $almacenamiento->id)->update(['tipo_disco_id' => $ids[$tipo]]);
            }
        });
    }
};
