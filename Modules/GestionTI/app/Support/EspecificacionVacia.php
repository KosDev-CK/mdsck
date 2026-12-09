<?php

namespace Modules\GestionTI\Support;

use Illuminate\Support\Str;

/**
 * Detecta los valores "relleno" que el Excel trae en procesador, RAM, disco y
 * sistema operativo cuando no hay dato real ("N/A", "NA", "No aplica", "Por
 * validar", "Pendiente"...). No son un valor del catálogo: significan "sin dato",
 * y se dejan vacíos para asignarlos después, al validar el equipo.
 */
class EspecificacionVacia
{
    /** Ya normalizados (minúsculas, sin acentos, sin espacios ni signos). */
    private const PLACEHOLDERS = [
        'na', 'n/a', 'noaplica', 'noaplic', 'porvalidar', 'pendiente', 'sindato', 'sindatos', 'sd', 's/d',
        'pordefinir', 'porconfirmar', 'ninguno', 'ninguna', 'desconocido', 'nodisponible', 'novalido',
    ];

    public static function es(?string $valor): bool
    {
        $normalizado = self::normalizar($valor);

        return $normalizado === '' || in_array($normalizado, self::PLACEHOLDERS, true);
    }

    /** El valor limpio, o null si está vacío o es un placeholder. */
    public static function limpiar(?string $valor): ?string
    {
        return self::es($valor) ? null : trim((string) $valor);
    }

    private static function normalizar(?string $valor): string
    {
        return (string) preg_replace('/[\s.\-_,;:]+/u', '', Str::lower(Str::ascii((string) $valor)));
    }
}
