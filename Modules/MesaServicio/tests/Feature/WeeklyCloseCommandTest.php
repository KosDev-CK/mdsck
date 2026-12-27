<?php

namespace Modules\MesaServicio\Tests\Feature;

use App\Models\User;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Modules\MesaServicio\Console\Commands\WeeklyCloseCommand;
use Modules\MesaServicio\Models\SdpReport;
use Modules\MesaServicio\Models\SdpReportRecipientEmail;
use Modules\MesaServicio\Models\SdpTicket;
use Modules\MesaServicio\Models\SdpTicketStatus;
use Modules\MesaServicio\Notifications\CierreSemanalGeneradoNotification;
use PhpOffice\PhpSpreadsheet\IOFactory;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class WeeklyCloseCommandTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');

        // Miércoles: la semana pasada completa es 07/12 (lunes) – 13/12 (domingo).
        $this->travelTo(Carbon::parse('2026-12-16 10:00:00'));
    }

    private function ticket(string $creado, array $attributes = []): SdpTicket
    {
        return SdpTicket::create(array_merge([
            'sdp_id' => (string) fake()->unique()->randomNumber(9),
            'asunto' => 'Ticket de prueba',
            'created_time' => Carbon::parse($creado),
        ], $attributes));
    }

    public function test_by_default_it_closes_last_week_from_monday_to_sunday_inclusive(): void
    {
        // Medianoche de México son las 06:00 UTC.
        $this->ticket('2026-12-07 05:59:59');
        $this->ticket('2026-12-07 06:00:00');
        $this->ticket('2026-12-14 05:59:59');
        $this->ticket('2026-12-14 06:00:00');

        $this->artisan('sdp:weekly-close')->assertExitCode(0);

        $report = SdpReport::sole();
        $this->assertSame(SdpReport::TIPO_SEMANAL, $report->tipo);
        $this->assertSame('2026-12-07', $report->periodo->toDateString());
        $this->assertSame(2, $report->resumen_metricas['total']);
        $this->assertArrayNotHasKey('estimado_combinados', $report->resumen_metricas);
        $this->assertSame('mesa-servicio/reportes/semanal/2026-12-07.xlsx', $report->ruta_archivo);
        Storage::disk('local')->assertExists($report->ruta_archivo);
    }

    public function test_the_week_starts_on_monday_regardless_of_the_locale(): void
    {
        Carbon::setLocale('en_US');

        $this->artisan('sdp:weekly-close', ['fecha' => '2026-11-29'])->assertExitCode(0);

        // El 29/11/2026 es domingo: pertenece a la semana que inició el 23/11.
        $this->assertSame('2026-11-23', SdpReport::sole()->periodo->toDateString());
    }

    public function test_any_day_of_a_week_regenerates_that_same_week(): void
    {
        $this->artisan('sdp:weekly-close', ['fecha' => '2026-11-23'])->assertExitCode(0);

        $this->ticket('2026-11-25 12:00:00');

        $this->artisan('sdp:weekly-close', ['fecha' => '2026-11-29'])->assertExitCode(0);

        $report = SdpReport::sole();
        $this->assertSame('2026-11-23', $report->periodo->toDateString());
        $this->assertSame(1, $report->resumen_metricas['total']);
    }

    public function test_an_invalid_date_argument_fails_without_creating_a_report(): void
    {
        foreach (['ayer', '2026-13-01', '2026-02-30', '07/12/2026', ''] as $fecha) {
            $this->artisan('sdp:weekly-close', ['fecha' => $fecha])->assertExitCode(1);
        }

        $this->assertSame(0, SdpReport::count());
    }

    public function test_it_includes_the_historical_backlog_up_to_the_end_of_the_week(): void
    {
        $abierto = SdpTicketStatus::create([
            'sdp_id' => 1, 'nombre' => 'Abierto', 'tipo' => SdpTicketStatus::TIPO_EN_CURSO, 'activo' => true,
        ]);
        $pendiente = ['sdp_ticket_status_id' => $abierto->id, 'estado_nombre' => 'Abierto', 'categoria' => 'Oracle'];

        $this->ticket('2025-03-01 09:00:00', $pendiente);
        $this->ticket('2026-12-13 23:00:00', $pendiente);
        // Posterior al cierre: no entra en el backlog de esa semana.
        $this->ticket('2026-12-15 09:00:00', $pendiente);

        $this->artisan('sdp:weekly-close')->assertExitCode(0);

        $report = SdpReport::sole();
        $this->assertSame(1, $report->resumen_metricas['total']);
        $this->assertSame(2, $report->resumen_metricas['backlog_historico_total']);
        $this->assertSame(2, $report->resumen_metricas['backlog_historico_por_categoria']['Oracle']);

        $hoja = IOFactory::load(Storage::disk('local')->path($report->ruta_archivo))->getSheetByName('Resumen');
        $valores = array_column($hoja->toArray(), 0);
        $this->assertContains('Backlog histórico (pendientes al cierre)', $valores);
        $this->assertSame('07/12/2026 – 13/12/2026', $hoja->getCell('B2')->getValue());
    }

    public function test_it_notifies_the_supervisor_role_and_each_recipient_email(): void
    {
        Notification::fake();

        $role = Role::findOrCreate(WeeklyCloseCommand::ROL_SUPERVISOR, 'web');
        $supervisor = User::factory()->create(['is_active' => true]);
        $supervisor->assignRole($role);
        $inactivo = User::factory()->create(['is_active' => false]);
        $inactivo->assignRole($role);
        SdpReportRecipientEmail::create(['email' => 'suelto@example.test']);

        $this->artisan('sdp:weekly-close')->assertExitCode(0);

        Notification::assertSentTo($supervisor, CierreSemanalGeneradoNotification::class, function ($notification) use ($supervisor) {
            return str_contains($notification->toMail($supervisor)->subject, '07/12/2026 – 13/12/2026');
        });
        Notification::assertNotSentTo($inactivo, CierreSemanalGeneradoNotification::class);
        Notification::assertSentOnDemand(
            CierreSemanalGeneradoNotification::class,
            fn ($notification, $channels, $notifiable) => $notifiable->routes['mail'] === 'suelto@example.test'
        );
    }

    public function test_it_is_scheduled_on_mondays_at_00_10(): void
    {
        $evento = collect(app(Schedule::class)->events())
            ->first(fn ($event) => str_contains((string) $event->command, 'sdp:weekly-close'));

        $this->assertNotNull($evento);
        $this->assertSame('10 0 * * 1', $evento->expression);
        $this->assertSame('America/Mexico_City', (string) $evento->timezone);
    }
}
