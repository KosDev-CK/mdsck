<?php

namespace Modules\MesaServicio\Notifications;

use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Facades\Route;
use Modules\MesaServicio\Models\SdpReport;

/**
 * Aviso de "ya se generó el cierre semanal" — calcada de
 * CierreDiarioGeneradoNotification (una clase por tipo de cierre, ver el
 * docblock de CierreMensualGeneradoNotification). Mismos destinatarios.
 */
class CierreSemanalGeneradoNotification extends Notification
{
    use Queueable;

    public function __construct(protected SdpReport $report)
    {
    }

    /**
     * @return array<int, string>
     */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $periodo = $this->report->periodoLegible();
        $metricas = $this->report->resumen_metricas;
        $total = $metricas['total'] ?? 0;

        $mail = (new MailMessage)
            ->subject("Cierre semanal de Mesa de Servicio — {$periodo}")
            ->greeting('Hola,')
            ->line("Se generó el cierre semanal de Mesa de Servicio correspondiente a la semana {$periodo}.")
            ->line("Total de tickets de la semana: {$total}.");

        $mail->line('Backlog pendiente al cierre: '.($metricas['backlog_historico_total'] ?? 0).'.');

        if (Route::has('mesaservicio.reportes.index')) {
            $mail->action('Ver reportes', route('mesaservicio.reportes.index'));
        }

        return $mail->line('El archivo Excel con el detalle completo está disponible para descargar desde la pantalla de Reportes.');
    }
}
