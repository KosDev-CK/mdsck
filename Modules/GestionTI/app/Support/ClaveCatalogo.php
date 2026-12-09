<?php

namespace Modules\GestionTI\Support;

use Illuminate\Support\Str;

/**
 * Clave de comparación para los catálogos de especificaciones (procesador, RAM,
 * almacenamiento, sistema operativo): dos textos que solo se diferencian en
 * mayúsculas, espacios, ceros decimales sobrantes o separadores dan la MISMA
 * clave ("16.00 Gb" = "16 GB" = "16Gb"; "256 Gb SSD |500 Gb" = "256 Gb SSD | 500 Gb";
 * "W 11" = "W11").
 *
 * El importador la usa para reutilizar el registro que ya existe (y que se haya
 * dejado como valor canónico al fusionar duplicados) en vez de recrear la variante
 * que trae el Excel cada vez que se reimporta.
 */
class ClaveCatalogo
{
    public static function de(?string $texto): string
    {
        $t = Str::lower(Str::ascii((string) $texto));
        // "16.00" / "8.0" → "16" / "8" (solo ceros decimales; "8.1" se conserva).
        $t = (string) preg_replace('/(\d+)[.,]0+(?=\D|$)/', '$1', $t);

        return (string) preg_replace('/\s+/u', '', $t);
    }
}
