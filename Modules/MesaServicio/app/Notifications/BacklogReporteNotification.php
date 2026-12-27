<?php

namespace Modules\MesaServicio\Notifications;

use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Messages\BroadcastMessage;
use Illuminate\Notifications\Notification;
use Modules\MesaServicio\Models\SdpReport;

/**
 * Aviso por la campanita (database + push en vivo, sin correo) a quien pidió
 * el reporte de backlog. Sin reporte significa que la generación falló.
 */
class BacklogReporteNotification extends Notification
{
    use Queueable;

    public function __construct(public ?SdpReport $report)
    {
    }

    /**
     * @return array<int, string>
     */
    public function via(object $notifiable): array
    {
        return ['database', 'broadcast'];
    }

    public function toArray(object $notifiable): array
    {
        if ($this->report === null) {
            return [
                'title' => 'No se pudo generar el backlog',
                'message' => 'La generación del reporte de backlog falló. Inténtalo de nuevo desde Reportes; si vuelve a fallar, avisa al administrador.',
            ];
        }

        $total = $this->report->resumen_metricas['total'] ?? 0;

        return [
            'title' => 'Backlog generado',
            'message' => "El backlog al {$this->report->periodo->format('d/m/Y')} está listo en Reportes, pestaña Backlog. Tickets pendientes: {$total}.",
        ];
    }

    public function toBroadcast(object $notifiable): BroadcastMessage
    {
        return new BroadcastMessage($this->toArray($notifiable));
    }
}
