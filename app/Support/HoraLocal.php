<?php

namespace App\Support;

use Illuminate\Support\Carbon;

/**
 * La base de datos guarda en UTC; lo que ve el usuario y el "hoy" de negocio
 * son de la zona `app.display_timezone`. Para mostrar una fecha CON HORA usa
 * `->enHoraLocal()` (macro registrado en AppServiceProvider). Las columnas de
 * solo fecha no se convierten: se correrían un día.
 */
final class HoraLocal
{
    public static function zona(): string
    {
        // Con un caché de configuración anterior (durante un despliegue) la llave no existe.
        return config('app.display_timezone') ?: 'America/Mexico_City';
    }

    public static function ahora(): Carbon
    {
        return now(self::zona());
    }

    /**
     * La fecha de hoy en la zona local, como medianoche en la zona de la app:
     * comparable con columnas `date`.
     */
    public static function hoy(): Carbon
    {
        return Carbon::parse(self::ahora()->toDateString());
    }

    /** Primer instante del día local 'Y-m-d', en UTC. */
    public static function inicioDelDia(string $fecha): Carbon
    {
        return Carbon::parse($fecha, self::zona())->startOfDay()->utc();
    }

    /** Último instante del día local 'Y-m-d', en UTC. */
    public static function finDelDia(string $fecha): Carbon
    {
        return Carbon::parse($fecha, self::zona())->endOfDay()->utc();
    }
}
