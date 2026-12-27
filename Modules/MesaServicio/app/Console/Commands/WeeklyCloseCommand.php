<?php

namespace Modules\MesaServicio\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Modules\MesaServicio\Console\Commands\Concerns\GeneratesCierreReports;
use Modules\MesaServicio\Models\SdpReport;
use Modules\MesaServicio\Models\SdpTicket;
use Modules\MesaServicio\Notifications\CierreSemanalGeneradoNotification;

/**
 * Cierre semanal de Mesa de Servicio. La semana va de lunes a domingo (fijado
 * explícitamente, sin depender del locale) y `periodo` es el lunes. Por
 * defecto procesa la semana pasada completa; el argumento opcional `fecha`
 * (Y-m-d, cualquier día de la semana) permite regenerar otra.
 *
 * Igual que el diario, incluye todo lo creado en el periodo sin filtrar por
 * estado, y agrega el backlog histórico al cierre del domingo (ver
 * Concerns\GeneratesCierreReports::construirBacklogHistorico()). No calcula la
 * métrica de folios combinados, que es propia del mensual.
 */
class WeeklyCloseCommand extends Command
{
    use GeneratesCierreReports;

    /**
     * Duplicado deliberadamente, mismo valor y mismo criterio que
     * DailyCloseCommand::ROL_SUPERVISOR.
     */
    public const ROL_SUPERVISOR = 'Supervisor Mesa de Servicio';

    protected $signature = 'sdp:weekly-close {fecha? : Cualquier día (Y-m-d) de la semana a cerrar, por defecto la semana pasada}';

    protected $description = 'Genera el cierre semanal de Mesa de Servicio (Excel + registro + notificación + backlog histórico)';

    public function handle(): int
    {
        $fechaArg = $this->argument('fecha');

        // checkdate() además de la forma: Carbon haría overflow silencioso
        // con una fecha como 2026-02-30.
        if ($fechaArg !== null && ! (preg_match('/^(\d{4})-(\d{2})-(\d{2})$/D', $fechaArg, $partes)
            && checkdate((int) $partes[2], (int) $partes[3], (int) $partes[1]))) {
            $this->error("Fecha inválida: {$fechaArg}. Usa el formato Y-m-d.");

            return self::FAILURE;
        }

        $dia = $fechaArg !== null ? Carbon::createFromFormat('Y-m-d', $fechaArg, SdpReport::ZONA_HORARIA) : now(SdpReport::ZONA_HORARIA)->subWeek();

        $periodoInicio = $dia->copy()->startOfWeek(Carbon::MONDAY)->startOfDay();
        $periodoFin = $periodoInicio->copy()->endOfWeek(Carbon::SUNDAY)->endOfDay();

        $tickets = SdpTicket::with(['technician', 'ticketStatus'])
            ->whereBetween('created_time', [$periodoInicio->copy()->utc(), $periodoFin->copy()->utc()])
            ->orderBy('created_time')
            ->get();

        $resumen = array_merge(
            $this->construirResumenBase($tickets),
            $this->construirBacklogHistorico($periodoFin->copy()->utc())
        );

        $rutaArchivo = "mesa-servicio/reportes/semanal/{$periodoInicio->toDateString()}.xlsx";

        $this->generarExcelCierre(
            $rutaArchivo,
            "{$periodoInicio->format('d/m/Y')} – {$periodoFin->format('d/m/Y')}",
            $tickets,
            $resumen,
            'Total de tickets de la semana',
            $this->filasExtraBacklog($resumen)
        );

        $report = $this->guardarReporte(SdpReport::TIPO_SEMANAL, $periodoInicio->toDateString(), $rutaArchivo, $resumen);

        $this->notificarSupervisoresYCorreos(self::ROL_SUPERVISOR, new CierreSemanalGeneradoNotification($report));

        $this->info("Cierre semanal generado para {$report->periodoLegible()} — {$tickets->count()} ticket(s).");

        return self::SUCCESS;
    }
}
