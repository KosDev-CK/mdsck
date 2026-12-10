<?php

namespace Modules\GestionTI\Support;

/**
 * Nombre "bonito" y uniforme con el que se guardan los valores de los catálogos de
 * especificaciones (procesador, RAM, almacenamiento, sistema operativo):
 *
 *   RAM            "4.00 Gb" / "16 gb" / "8Gb"        → "4 GB" / "16 GB" / "8 GB"
 *   Almacenamiento "500 Gb SSD" / "250 Gb (SSD)"      → "500 GB SSD" / "250 GB SSD"
 *                  "256 Gb SSD |500 Gb"               → "256 GB SSD | 500 GB"
 *   Sistema op.    "W 11" / "W 8.1"                   → "W11" / "W8.1"
 *
 * Es deliberadamente conservador: solo normaliza unidades, mayúsculas del tipo de disco,
 * ceros decimales sobrantes, paréntesis alrededor del tipo y espacios. NO adivina
 * capacidades ("1.500 Gb" se conserva) ni corrige typos ("512 Gd SSD"): eso se revisa a mano.
 */
class FormatoEspecificacion
{
    public const PROCESADOR = 'procesador';

    public const RAM = 'ram';

    public const ALMACENAMIENTO = 'almacenamiento';

    public const SISTEMA_OPERATIVO = 'sistema_operativo';

    public static function visible(string $catalogo, ?string $texto): string
    {
        $t = trim((string) preg_replace('/\s+/u', ' ', (string) $texto));

        return match ($catalogo) {
            self::RAM => self::capacidad($t, false),
            self::ALMACENAMIENTO => self::capacidad($t, true),
            self::SISTEMA_OPERATIVO => (string) preg_replace('/^(W)\s+(\d)/i', '$1$2', $t),
            default => $t,
        };
    }

    /** ¿El texto ya tiene el formato estándar de capacidad ("512 GB SSD", "256 GB SSD | 1000 GB")? */
    public static function esCapacidadEstandar(string $texto, bool $conTipo = true): bool
    {
        $tipo = $conTipo ? '( (SSD|HDD|NVMe))?' : '';

        return (bool) preg_match('/^\d+(\.\d+)? (GB|TB)'.$tipo.'( \| \d+(\.\d+)? (GB|TB)'.$tipo.')*$/', $texto);
    }

    private static function capacidad(string $t, bool $conTipo): string
    {
        if ($t === '') {
            return '';
        }

        $partes = array_map(fn (string $parte) => self::parteCapacidad($parte, $conTipo), explode('|', $t));

        return implode(' | ', array_filter($partes, fn (string $p) => $p !== ''));
    }

    private static function parteCapacidad(string $parte, bool $conTipo): string
    {
        $p = trim(str_replace(['(', ')'], ' ', $parte));

        // "16.00 Gb" / "512gb" / "256 G" → "16 GB" / "512 GB" / "256 GB"; "2 Tb" → "2 TB".
        $p = (string) preg_replace_callback('/(\d+(?:[.,]\d+)?)\s*(gb|tb|g)(?![a-z])/i', function (array $m) {
            $numero = (string) preg_replace('/[.,]0+$/', '', $m[1]); // solo ceros decimales ("8.00" → "8"; "1.500" se conserva)
            $unidad = strtolower($m[2]) === 'tb' ? 'TB' : 'GB';

            return $numero.' '.$unidad;
        }, $p);

        if ($conTipo) {
            $p = (string) preg_replace_callback('/\b(ssd|hdd|nvme)\b/i', fn (array $m) => strtolower($m[1]) === 'nvme' ? 'NVMe' : strtoupper($m[1]), $p);
        }

        return trim((string) preg_replace('/\s+/u', ' ', $p));
    }
}
