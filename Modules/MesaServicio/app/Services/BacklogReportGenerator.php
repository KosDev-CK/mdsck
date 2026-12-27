<?php

namespace Modules\MesaServicio\Services;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Modules\MesaServicio\Console\Commands\Concerns\GeneratesCierreReports;
use Modules\MesaServicio\Models\SdpReport;
use Modules\MesaServicio\Models\SdpTicket;
use Modules\MesaServicio\Models\SdpTicketStatus;

/**
 * Reporte de backlog bajo demanda: todo lo pendiente creado hasta el fin de
 * ayer, sin límite inferior. Lo usan Jobs\GenerarBacklogReporte (botón de la
 * pantalla) y Console\Commands\BacklogReportCommand. No notifica a nadie.
 *
 * El estado es el ACTUAL en sdp_tickets (no hay historial de estados). Un
 * ticket se considera pendiente si su estado relacionado es de tipo en_curso
 * o, cuando no tiene la relación (sdp_ticket_status_id nulo), si su
 * estado_nombre coincide con un estado en_curso del catálogo — mismo match por
 * nombre que ya usa el resumen "Por estado".
 */
class BacklogReportGenerator
{
    use GeneratesCierreReports;

    /**
     * Solo lo que usan el Excel y el resumen: raw_payload y resolucion harían
     * inviable en memoria un backlog de miles de tickets.
     */
    private const COLUMNAS = [
        'id', 'display_id', 'asunto', 'sdp_technician_id', 'sdp_ticket_status_id', 'estado_nombre',
        'categoria', 'subcategoria', 'solicitante_nombre', 'departamento', 'prioridad',
        'created_time', 'resolved_time', 'completed_time',
    ];

    /** PhpSpreadsheet arma el libro completo en memoria (~260 MB con 15 mil tickets). */
    private const MEMORIA_MINIMA = '512M';

    /**
     * "Ayer" es el día del usuario, no el de la app (UTC): sin esto, a partir
     * de las 18:00 en México el corte incluiría los tickets de hoy.
     */
    private const ZONA_HORARIA = 'America/Mexico_City';

    public function generar(): SdpReport
    {
        $this->asegurarMemoria();

        $corte = now(self::ZONA_HORARIA)->subDay()->endOfDay();
        $periodo = $corte->toDateString();
        // Las fechas de sdp_tickets están en UTC y la consulta no convierte zonas.
        $corteUtc = $corte->copy()->utc();

        $tickets = $this->pendientes($corteUtc)
            ->select(self::COLUMNAS)
            ->with('technician:id,nombre')
            ->orderBy('created_time')
            ->get();

        $resumen = $this->construirResumenBase($tickets);
        // En un reporte de pendientes el grupo "Completado" solo sería ruido.
        $resumen['por_estado']['grupos'] = array_values(array_filter(
            $resumen['por_estado']['grupos'],
            fn (array $grupo) => $grupo['tipo'] === SdpTicketStatus::TIPO_EN_CURSO
        ));
        $resumen['por_categoria'] = $tickets
            ->countBy(fn (SdpTicket $ticket) => $ticket->categoria ?: 'Sin categoría')
            ->sortDesc()
            ->all();
        $resumen['por_anio'] = $tickets
            ->countBy(fn (SdpTicket $ticket) => $ticket->created_time->copy()->setTimezone(self::ZONA_HORARIA)->year)
            ->sortKeys()
            ->all();
        $resumen['sin_estado_catalogado'] = $this->sinEstadoCatalogado($corteUtc);

        $rutaArchivo = "mesa-servicio/reportes/backlog/{$periodo}.xlsx";

        $this->generarExcelCierre(
            $rutaArchivo,
            "Pendientes creados hasta el {$corte->format('d/m/Y')} (estado actual)",
            $tickets,
            $resumen,
            'Total de tickets pendientes',
            $this->filasExtraCategoriaYAnio($resumen),
            conCompletados: false
        );

        return $this->guardarReporte(SdpReport::TIPO_BACKLOG, $periodo, $rutaArchivo, $resumen);
    }

    /** Sube memory_limit si es menor a lo necesario; nunca lo baja. */
    private function asegurarMemoria(): void
    {
        $actual = ini_get('memory_limit');

        if ($actual !== '-1' && ini_parse_quantity($actual) < ini_parse_quantity(self::MEMORIA_MINIMA)) {
            ini_set('memory_limit', self::MEMORIA_MINIMA);
        }
    }

    /**
     * Tickets que no se pueden clasificar (ni relación ni nombre en el
     * catálogo): quedan fuera del reporte y se informa cuántos son.
     */
    private function sinEstadoCatalogado(Carbon $corte): int
    {
        return SdpTicket::query()
            ->where('created_time', '<=', $corte)
            ->whereNull('sdp_ticket_status_id')
            ->where(fn (Builder $query) => $query
                ->whereNull('estado_nombre')
                ->orWhereNotIn('estado_nombre', SdpTicketStatus::pluck('nombre')))
            ->count();
    }

    /**
     * @return array<int, array{0: string|int, 1: mixed}>
     */
    private function filasExtraCategoriaYAnio(array $resumen): array
    {
        $filas = [['Por categoría', '']];

        foreach ($resumen['por_categoria'] as $categoria => $conteo) {
            $filas[] = [(string) $categoria, $conteo];
        }

        $filas[] = ['', ''];
        $filas[] = ['Antigüedad por año de creación', ''];

        foreach ($resumen['por_anio'] as $anio => $conteo) {
            $filas[] = [(string) $anio, $conteo];
        }

        $filas[] = ['', ''];
        $filas[] = ['Excluidos por no tener estado catalogado', $resumen['sin_estado_catalogado']];

        return $filas;
    }
}
