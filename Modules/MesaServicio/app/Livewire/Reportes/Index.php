<?php

namespace Modules\MesaServicio\Livewire\Reportes;

use Illuminate\Support\Facades\Storage;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Url;
use Livewire\Component;
use Modules\MesaServicio\Models\SdpReport;

/**
 * Historial de cierres (Fase 4) — solo lectura + descarga. La generación
 * real de cada reporte la hacen los comandos sdp:daily-close, sdp:weekly-close
 * y sdp:monthly-close (vía el scheduler), esta pantalla no dispara cierres
 * manuales. Cada tipo de cierre tiene su propia pestaña.
 */
#[Layout('layouts.app')]
class Index extends Component
{
    #[Url(as: 'tab')]
    public string $tabActiva = SdpReport::TIPO_DIARIO;

    /**
     * Las pestañas, en el orden en que se muestran, con sus textos.
     *
     * @return array<string, array{etiqueta: string, descripcion: string, vacio: string}>
     */
    public static function pestanas(): array
    {
        return [
            SdpReport::TIPO_DIARIO => [
                'etiqueta' => 'Diario',
                'descripcion' => 'El cierre diario se genera automáticamente cada madrugada. Descarga el Excel de cualquier día ya cerrado.',
                'vacio' => 'El primer cierre diario aparecerá aquí después de la primera corrida de php artisan sdp:daily-close.',
            ],
            SdpReport::TIPO_SEMANAL => [
                'etiqueta' => 'Semanal',
                'descripcion' => 'El cierre semanal se genera automáticamente cada lunes y cubre la semana anterior, de lunes a domingo, con el backlog pendiente al cierre.',
                'vacio' => 'El primer cierre semanal aparecerá aquí después de la primera corrida de php artisan sdp:weekly-close.',
            ],
            SdpReport::TIPO_MENSUAL => [
                'etiqueta' => 'Cierre mensual',
                'descripcion' => 'El cierre mensual se genera automáticamente el día 1 y cubre el mes anterior completo, con folios combinados y backlog pendiente al cierre.',
                'vacio' => 'El primer cierre mensual aparecerá aquí después de la primera corrida de php artisan sdp:monthly-close.',
            ],
        ];
    }

    public function mount(): void
    {
        $this->normalizarTab();
    }

    public function setTab(string $tipo): void
    {
        $this->tabActiva = $tipo;
        $this->normalizarTab();
    }

    private function normalizarTab(): void
    {
        if (! array_key_exists($this->tabActiva, self::pestanas())) {
            $this->tabActiva = SdpReport::TIPO_DIARIO;
        }
    }

    /**
     * Lee el archivo ya guardado en el disco privado y lo transmite tal cual
     * — no regenera el Excel al vuelo (a diferencia de
     * Modules\FormBuilder\Livewire\Links\Show::exportPdf(), que sí genera el
     * PDF en el momento). Se usa Storage::get() + streamDownload() en vez de
     * Storage::download() porque este último no acepta un nombre de archivo
     * de descarga distinto al basename real cuando el disco no expone URL
     * pública (disco 'local' privado) sin pasos extra.
     */
    public function download(int $reportId)
    {
        $report = SdpReport::findOrFail($reportId);

        abort_unless(Storage::disk('local')->exists($report->ruta_archivo), 404);

        return response()->streamDownload(
            fn () => print Storage::disk('local')->get($report->ruta_archivo),
            $report->downloadFilename()
        );
    }

    public function render()
    {
        $this->normalizarTab();

        return view('mesaservicio::livewire.reportes.index', [
            'pestanas' => self::pestanas(),
            // Tope defensivo por tipo (no global), mismo criterio que Livewire\Tecnicos\Show (ver
            // docs/mesaservicio-progreso.md, Fase 2) — el repo todavía no
            // tiene un componente de paginación reusable.
            'reports' => SdpReport::where('tipo', $this->tabActiva)->orderByDesc('periodo')->limit(100)->get(),
        ]);
    }
}
