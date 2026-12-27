<?php

namespace Modules\MesaServicio\Jobs;

use App\Models\User;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Cache;
use Modules\MesaServicio\Notifications\BacklogReporteNotification;
use Modules\MesaServicio\Services\BacklogReportGenerator;
use Throwable;

/**
 * Genera el reporte de backlog en segundo plano y avisa por la campanita solo
 * a quien lo pidió.
 *
 * Solo puede haber uno a la vez: en vez de ShouldBeUnique se usa una marca en
 * caché propia, porque la pantalla también necesita saber si hay uno en curso
 * (para deshabilitar el botón y refrescar la lista). Se encola siempre con
 * encolar(), nunca con dispatch() directo.
 */
class GenerarBacklogReporte implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    private const MARCA = 'mesaservicio:backlog-en-curso';

    /** Si el worker no está corriendo, la marca expira sola y se puede reintentar. */
    private const MARCA_SEGUNDOS = 900;

    /** Menor que el retry_after (90 s) de la conexión, para que nunca corra dos veces. */
    public int $timeout = 80;

    public int $tries = 1;

    public bool $failOnTimeout = true;

    public function __construct(public int $userId)
    {
    }

    /**
     * @return bool false si ya había uno en curso y no se encoló nada.
     */
    public static function encolar(User $user): bool
    {
        if (! Cache::add(self::MARCA, $user->id, self::MARCA_SEGUNDOS)) {
            return false;
        }

        try {
            static::dispatch($user->id);
        } catch (Throwable $e) {
            Cache::forget(self::MARCA);

            throw $e;
        }

        return true;
    }

    public static function enCurso(): bool
    {
        return Cache::has(self::MARCA);
    }

    public function handle(BacklogReportGenerator $generador): void
    {
        $report = $generador->generar();

        Cache::forget(self::MARCA);

        User::find($this->userId)?->notify(new BacklogReporteNotification($report));
    }

    public function failed(?Throwable $exception): void
    {
        Cache::forget(self::MARCA);

        User::find($this->userId)?->notify(new BacklogReporteNotification(null));
    }
}
