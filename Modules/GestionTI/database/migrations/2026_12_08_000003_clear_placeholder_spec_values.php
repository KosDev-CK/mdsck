<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Limpieza de datos: el Excel traía "N/A", "NA", "No aplica", "Por validar",
 * "Pendiente"... en procesador, RAM, almacenamiento y sistema operativo, y la
 * migración anterior los convirtió en registros del catálogo. Eso no es un
 * valor real, es "sin dato": aquí se dejan vacíos los activos / artículos /
 * asignaciones que los usaban (para asignarlos al validar) y se borran esos
 * registros del catálogo, que ya no usa nadie.
 *
 * No es reversible (no hay forma de saber qué texto traía cada uno), `down()` no
 * hace nada. El importador ya trata esos valores como vacíos (ver
 * `EspecificacionVacia`), así que una reimportación no los recrea.
 */
return new class extends Migration
{
    private const PLACEHOLDERS = [
        'na', 'n/a', 'noaplica', 'noaplic', 'porvalidar', 'pendiente', 'sindato', 'sindatos', 'sd', 's/d',
        'pordefinir', 'porconfirmar', 'ninguno', 'ninguna', 'desconocido', 'nodisponible', 'novalido',
    ];

    /** catálogo => [ [tabla, columna], ... ] que lo referencian */
    private const USOS = [
        'procesadores' => [['assets', 'procesador_id'], ['articulos_solicitud', 'procesador_id']],
        'rams' => [['assets', 'ram_id'], ['articulos_solicitud', 'ram_id']],
        'almacenamientos' => [['assets', 'almacenamiento_id'], ['articulos_solicitud', 'almacenamiento_id']],
        'sistemas_operativos' => [['assets', 'sistema_operativo_id'], ['asset_assignments', 'sistema_operativo_id']],
    ];

    public function up(): void
    {
        foreach (self::USOS as $catalogo => $usos) {
            $ids = DB::table($catalogo)->get(['id', 'nombre'])
                ->filter(fn ($fila) => $this->esPlaceholder($fila->nombre))
                ->pluck('id')
                ->all();

            if ($ids === []) {
                continue;
            }

            foreach ($usos as [$tabla, $columna]) {
                DB::table($tabla)->whereIn($columna, $ids)->update([$columna => null]);
            }

            DB::table($catalogo)->whereIn('id', $ids)->delete();
        }
    }

    public function down(): void
    {
        // Irreversible a propósito: ver el docblock.
    }

    private function esPlaceholder(?string $valor): bool
    {
        $texto = mb_strtolower(strtr((string) $valor, ['á' => 'a', 'é' => 'e', 'í' => 'i', 'ó' => 'o', 'ú' => 'u', 'Á' => 'a', 'É' => 'e', 'Í' => 'i', 'Ó' => 'o', 'Ú' => 'u']));
        $normalizado = (string) preg_replace('/[\s.\-_,;:]+/u', '', $texto);

        return $normalizado === '' || in_array($normalizado, self::PLACEHOLDERS, true);
    }
};
