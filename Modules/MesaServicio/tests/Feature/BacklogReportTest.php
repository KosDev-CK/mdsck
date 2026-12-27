<?php

namespace Modules\MesaServicio\Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Modules\MesaServicio\Jobs\GenerarBacklogReporte;
use Modules\MesaServicio\Models\GrupoAnalitico;
use Modules\MesaServicio\Models\SdpTechnician;
use Modules\MesaServicio\Models\SdpReport;
use Modules\MesaServicio\Models\SdpReportRecipientEmail;
use Modules\MesaServicio\Models\SdpTicket;
use Modules\MesaServicio\Models\SdpTicketStatus;
use Modules\MesaServicio\Notifications\BacklogReporteNotification;
use PhpOffice\PhpSpreadsheet\IOFactory;
use RuntimeException;
use Tests\TestCase;

class BacklogReportTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');
        $this->travelTo(Carbon::parse('2026-12-23 10:00:00'));
    }

    private function estado(string $nombre, string $tipo): SdpTicketStatus
    {
        return SdpTicketStatus::create([
            'sdp_id' => fake()->unique()->randomNumber(9), 'nombre' => $nombre, 'tipo' => $tipo, 'activo' => true,
        ]);
    }

    private function ticket(string $creado, ?SdpTicketStatus $estado, array $attributes = []): SdpTicket
    {
        return SdpTicket::create(array_merge([
            'sdp_id' => (string) fake()->unique()->randomNumber(9),
            'asunto' => 'Ticket de prueba',
            'created_time' => Carbon::parse($creado),
            'sdp_ticket_status_id' => $estado?->id,
            'estado_nombre' => $estado?->nombre,
        ], $attributes));
    }

    public function test_it_includes_everything_pending_up_to_yesterday_regardless_of_age(): void
    {
        $abierto = $this->estado('Abierto', SdpTicketStatus::TIPO_EN_CURSO);
        $cerrado = $this->estado('Cerrado', SdpTicketStatus::TIPO_COMPLETADO);

        $this->ticket('2019-01-05 09:00:00', $abierto, ['categoria' => 'Oracle']);
        // 23:59:59 del día 22 en México.
        $this->ticket('2026-12-23 05:59:59', $abierto);
        // Sin relación al catálogo, pero con nombre de estado pendiente.
        $this->ticket('2025-06-01 09:00:00', null, ['estado_nombre' => 'Abierto']);
        // Fuera: de hoy, completado, completado solo por nombre y sin catalogar.
        $this->ticket('2026-12-23 06:00:00', $abierto);
        $this->ticket('2020-01-01 09:00:00', $cerrado);
        $this->ticket('2020-01-02 09:00:00', null, ['estado_nombre' => 'Cerrado']);
        $this->ticket('2020-01-03 09:00:00', null, ['estado_nombre' => 'Estado nuevo']);
        $this->ticket('2020-01-04 09:00:00', null);

        $this->artisan('sdp:backlog-report')->assertExitCode(0);

        $report = SdpReport::sole();
        $this->assertSame(SdpReport::TIPO_BACKLOG, $report->tipo);
        $this->assertSame('2026-12-22', $report->periodo->toDateString());
        $this->assertSame(3, $report->resumen_metricas['total']);
        $this->assertSame([2019 => 1, 2025 => 1, 2026 => 1], $report->resumen_metricas['por_anio']);
        $this->assertSame(2, $report->resumen_metricas['por_categoria']['Sin categoría']);
        $this->assertSame(2, $report->resumen_metricas['sin_estado_catalogado']);

        $libro = IOFactory::load(Storage::disk('local')->path($report->ruta_archivo));
        $this->assertSame(3, $libro->getSheetByName('Detalle')->getHighestRow() - 1);
        $resumen = $libro->getSheetByName('Resumen')->toArray();
        $etiquetas = array_column($resumen, 0);
        foreach (['Por estado', 'Por grupo analítico y técnico', 'Por categoría', 'Antigüedad por año de creación'] as $bloque) {
            $this->assertContains($bloque, $etiquetas);
        }
        $this->assertNotContains('Tipo: Completado', $etiquetas);
        $encabezado = $resumen[array_search('Grupo analítico / Técnico', $etiquetas, true)];
        $this->assertSame(['Grupo analítico / Técnico', 'En Curso', 'Escalado a Proveedor', 'Total'], array_slice($encabezado, 0, 4));
    }

    public function test_it_splits_the_backlog_by_analytical_group_and_technician(): void
    {
        $abierto = $this->estado('Abierto', SdpTicketStatus::TIPO_EN_CURSO);
        // Nombre con caracteres no válidos para una hoja y de más de 31.
        $grupo = GrupoAnalitico::create(['nombre' => 'Nivel 2: Soporte Aplicativos / Oracle', 'activo' => true]);
        $ana = SdpTechnician::create(['sdp_id' => '1', 'nombre' => 'Ana', 'grupo_analitico_id' => $grupo->id]);
        $beto = SdpTechnician::create(['sdp_id' => '2', 'nombre' => 'Beto', 'grupo_analitico_id' => $grupo->id]);
        $sinGrupo = SdpTechnician::create(['sdp_id' => '3', 'nombre' => 'Carla']);

        $this->ticket('2026-01-01 09:00:00', $abierto, ['sdp_technician_id' => $ana->id]);
        $this->ticket('2026-01-02 09:00:00', $abierto, ['sdp_technician_id' => $beto->id]);
        $this->ticket('2026-01-03 09:00:00', $abierto, ['sdp_technician_id' => $beto->id]);
        $this->ticket('2026-01-04 09:00:00', $abierto, ['sdp_technician_id' => $sinGrupo->id]);
        $this->ticket('2026-01-05 09:00:00', $abierto);

        $this->artisan('sdp:backlog-report')->assertExitCode(0);

        $report = SdpReport::sole();
        $grupos = $report->resumen_metricas['por_grupo_analitico'];
        $this->assertSame([$grupo->nombre, 'Sin grupo analítico'], array_column($grupos, 'grupo'));
        $this->assertSame([3, 2], array_column($grupos, 'total'));
        $this->assertSame(['Beto', 'Ana'], array_column($grupos[0]['tecnicos'], 'tecnico'));

        $libro = IOFactory::load(Storage::disk('local')->path($report->ruta_archivo));
        $this->assertSame(
            ['Resumen', 'Detalle', 'Nivel 2  Soporte Aplicativos', 'Sin grupo analítico'],
            array_map('rtrim', $libro->getSheetNames())
        );
        $hoja = $libro->getSheet(2)->toArray();
        $this->assertSame(['Beto', 'Beto', 'Ana'], array_column(array_slice($hoja, 1), 2));
        $this->assertSame('Grupo analítico', $libro->getSheetByName('Detalle')->getCell('C1')->getValue());
    }

    public function test_the_cutoff_day_follows_mexico_time_not_utc(): void
    {
        $abierto = $this->estado('Abierto', SdpTicketStatus::TIPO_EN_CURSO);
        // 26/12 a las 22:47 en México, ya 27/12 en UTC.
        $this->travelTo(Carbon::parse('2026-12-27 04:47:00'));
        $this->ticket('2026-12-26 05:59:59', $abierto);
        $this->ticket('2026-12-26 06:00:00', $abierto);

        $this->artisan('sdp:backlog-report')->assertExitCode(0);

        $report = SdpReport::sole();
        $this->assertSame('2026-12-25', $report->periodo->toDateString());
        $this->assertSame(1, $report->resumen_metricas['total']);
    }

    public function test_generating_twice_the_same_day_replaces_the_report(): void
    {
        $this->artisan('sdp:backlog-report')->assertExitCode(0);
        $this->artisan('sdp:backlog-report')->assertExitCode(0);

        $this->assertSame(1, SdpReport::count());
    }

    public function test_the_command_notifies_nobody(): void
    {
        Notification::fake();

        $this->artisan('sdp:backlog-report')->assertExitCode(0);

        Notification::assertNothingSent();
    }

    public function test_the_job_notifies_only_the_requester_without_email(): void
    {
        Notification::fake();
        $solicitante = User::factory()->create(['is_active' => true]);
        $otro = User::factory()->create(['is_active' => true]);
        SdpReportRecipientEmail::create(['email' => 'suelto@example.test']);

        // La cola en pruebas es 'sync': el job corre aquí mismo.
        $this->assertTrue(GenerarBacklogReporte::encolar($solicitante));

        $this->assertFalse(GenerarBacklogReporte::enCurso());
        $this->assertSame(1, SdpReport::count());
        Notification::assertSentTo($solicitante, BacklogReporteNotification::class, function ($notification, array $channels) use ($solicitante) {
            return $channels === ['database', 'broadcast']
                && $notification->toArray($solicitante)['title'] === 'Backlog generado';
        });
        Notification::assertNotSentTo($otro, BacklogReporteNotification::class);
        Notification::assertCount(1);
    }

    public function test_a_failed_job_notifies_the_failure_and_frees_the_button(): void
    {
        Notification::fake();
        $solicitante = User::factory()->create(['is_active' => true]);
        \Illuminate\Support\Facades\Queue::fake();
        GenerarBacklogReporte::encolar($solicitante);

        (new GenerarBacklogReporte($solicitante->id))->failed(new RuntimeException('boom'));

        $this->assertFalse(GenerarBacklogReporte::enCurso());
        Notification::assertSentTo($solicitante, BacklogReporteNotification::class, function ($notification) use ($solicitante) {
            return $notification->report === null
                && $notification->toArray($solicitante)['title'] === 'No se pudo generar el backlog';
        });
    }

    public function test_the_job_times_out_before_the_queue_would_retry_it(): void
    {
        $this->assertLessThan(config('queue.connections.database.retry_after'), (new GenerarBacklogReporte(1))->timeout);
    }
}
