<?php

namespace Modules\MesaServicio\Support;

/**
 * Fila ligera de un ticket para la pestaña Resumen del Dashboard Ejecutivo,
 * que carga en memoria todos los tickets del periodo.
 *
 * No es un modelo Eloquent a propósito: en producción el periodo de un año
 * agotaba el `memory_limit` de PHP-FPM (128MB) hidratando un `SdpTicket` por
 * fila. Aquí las fechas se quedan como texto 'Y-m-d H:i:s' (sin un Carbon por
 * cada acceso) y los textos repetidos se comparten entre filas.
 */
final class TicketResumen
{
    public int $id;

    public string $created_time;

    public ?string $responded_time;

    public ?string $resolved_time;

    public ?string $completed_time;

    public ?string $prioridad;

    public ?string $nivel;

    public ?string $categoria;

    public ?string $departamento;

    public ?string $tipo_solicitud;

    public ?string $combinado_con_display_id;

    /** `tipo` del estado relacionado ({@see \Modules\MesaServicio\Models\SdpTicketStatus}). */
    public ?string $estado_tipo;

    /** Evaluación de SLA ya calculada; las filas con el mismo resultado comparten el arreglo. */
    public ?array $evaluacionSla = null;

    /**
     * @param  array<int, string>  $tiposPorEstado  id del estado => tipo
     * @param  array<string, string>  $textos  textos ya vistos, para no duplicarlos
     */
    public static function desdeFila(object $fila, array $tiposPorEstado, array &$textos): self
    {
        $compartido = function (?string $texto) use (&$textos): ?string {
            return $texto === null ? null : ($textos[$texto] ??= $texto);
        };

        $ticket = new self;
        $ticket->id = (int) $fila->id;
        $ticket->created_time = $fila->created_time;
        $ticket->responded_time = $fila->responded_time;
        $ticket->resolved_time = $fila->resolved_time;
        $ticket->completed_time = $fila->completed_time;
        $ticket->prioridad = $compartido($fila->prioridad);
        $ticket->nivel = $compartido($fila->nivel);
        $ticket->categoria = $compartido($fila->categoria);
        $ticket->departamento = $compartido($fila->departamento);
        $ticket->tipo_solicitud = $compartido($fila->tipo_solicitud);
        $ticket->combinado_con_display_id = $fila->combinado_con_display_id;
        $ticket->estado_tipo = $tiposPorEstado[$fila->sdp_ticket_status_id] ?? null;

        return $ticket;
    }

    /** Prefijo de la fecha de creación: 7 = 'Y-m', 10 = 'Y-m-d', 13 = 'Y-m-d H'. */
    public function periodo(int $longitud): string
    {
        return substr($this->created_time, 0, $longitud);
    }

    /** Minutos transcurridos entre la creación y la fecha dada, siempre positivos. */
    public function minutosHasta(string $fecha): float
    {
        return abs(strtotime($fecha) - strtotime($this->created_time)) / 60;
    }
}
