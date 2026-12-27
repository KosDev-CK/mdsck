<?php

namespace Modules\MesaServicio\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\Storage;
use Modules\MesaServicio\Services\BacklogReportGenerator;

/**
 * Genera el reporte de backlog de forma síncrona, sin notificar a nadie.
 */
class BacklogReportCommand extends Command
{
    protected $signature = 'sdp:backlog-report';

    protected $description = 'Genera el reporte de todo lo pendiente al día de ayer (sin notificaciones)';

    public function handle(BacklogReportGenerator $generador): int
    {
        $report = $generador->generar();

        $this->info("Backlog {$report->periodoLegible()} — {$report->resumen_metricas['total']} ticket(s) pendiente(s).");
        $this->line("Excluidos por no tener estado catalogado: {$report->resumen_metricas['sin_estado_catalogado']}.");
        $this->line('Archivo: '.Storage::disk('local')->path($report->ruta_archivo));

        return self::SUCCESS;
    }
}
