<?php

namespace Modules\MesaServicio\Tests\Feature\Reportes;

use App\Models\Screen;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Modules\MesaServicio\Jobs\GenerarBacklogReporte;
use Modules\MesaServicio\Livewire\Reportes\Index;
use Modules\MesaServicio\Models\SdpReport;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class IndexTest extends TestCase
{
    use RefreshDatabase;

    private function actingUser(): User
    {
        $screen = Screen::create([
            'module' => 'MesaServicio',
            'group_label' => 'Mesa de Servicio',
            'name' => 'Reportes',
            'slug' => 'mesaservicio-reportes',
            'route_name' => 'mesaservicio.reportes.index',
            'permission_name' => 'screens.mesaservicio-reportes.manage',
            'icon' => 'document-arrow-down',
            'order' => 3,
        ]);

        $role = Role::findOrCreate('Reportes Mesa de Servicio Test', 'web');
        $role->givePermissionTo($screen->permission_name);

        $user = User::factory()->create(['is_active' => true]);
        $user->assignRole($role);

        return $user;
    }

    private function reporte(array $overrides = []): SdpReport
    {
        return SdpReport::create(array_replace([
            'tipo' => SdpReport::TIPO_DIARIO,
            'periodo' => today()->subDay()->toDateString(),
            'ruta_archivo' => 'mesa-servicio/reportes/diario/'.today()->subDay()->toDateString().'.xlsx',
            'resumen_metricas' => ['total' => 5, 'por_estado' => [], 'por_tecnico' => []],
            'generado_en' => now(),
        ], $overrides));
    }

    public function test_route_requires_the_screen_permission(): void
    {
        $user = User::factory()->create(['is_active' => true]);

        $this->actingAs($user)->get('/mesa-servicio/reportes')->assertForbidden();
    }

    public function test_it_lists_reports_ordered_by_period_descending(): void
    {
        $viejo = $this->reporte(['periodo' => today()->subDays(3)->toDateString()]);
        $reciente = $this->reporte(['periodo' => today()->subDay()->toDateString()]);

        $this->actingAs($this->actingUser());

        $component = Livewire::test(Index::class);

        $reports = $component->viewData('reports');
        $this->assertSame([$reciente->id, $viejo->id], $reports->pluck('id')->all());
    }

    public function test_each_tab_lists_only_its_own_type_of_report(): void
    {
        $diario = $this->reporte();
        $semanal = $this->reporte(['tipo' => SdpReport::TIPO_SEMANAL, 'periodo' => '2026-12-07']);
        $mensual = $this->reporte(['tipo' => SdpReport::TIPO_MENSUAL, 'periodo' => '2026-11-01']);

        $this->actingAs($this->actingUser());

        $component = Livewire::test(Index::class)->assertSet('tabActiva', 'diario');
        $this->assertSame([$diario->id], $component->viewData('reports')->pluck('id')->all());

        $component->call('setTab', 'semanal')
            ->assertSee('07/12/2026 – 13/12/2026')
            ->assertSee('cada lunes');
        $this->assertSame([$semanal->id], $component->viewData('reports')->pluck('id')->all());

        $component->call('setTab', 'mensual')->assertSee('Noviembre 2026');
        $this->assertSame([$mensual->id], $component->viewData('reports')->pluck('id')->all());
    }

    public function test_the_active_tab_is_read_from_the_url(): void
    {
        $this->actingAs($this->actingUser());

        Livewire::withQueryParams(['tab' => 'mensual'])
            ->test(Index::class)
            ->assertSet('tabActiva', 'mensual');
    }

    public function test_an_invalid_tab_falls_back_to_daily(): void
    {
        $this->actingAs($this->actingUser());

        Livewire::withQueryParams(['tab' => 'anual'])
            ->test(Index::class)
            ->assertSet('tabActiva', 'diario')
            ->call('setTab', 'semanal')
            ->call('setTab', 'otra')
            ->assertSet('tabActiva', 'diario')
            ->set('tabActiva', 'manipulada')
            ->assertSet('tabActiva', 'diario');
    }

    public function test_each_tab_has_its_own_empty_state_mentioning_its_command(): void
    {
        $this->actingAs($this->actingUser());

        Livewire::test(Index::class)
            ->assertSee('php artisan sdp:daily-close')
            ->call('setTab', 'semanal')
            ->assertSee('php artisan sdp:weekly-close')
            ->assertDontSee('php artisan sdp:daily-close')
            ->call('setTab', 'mensual')
            ->assertSee('php artisan sdp:monthly-close');
    }

    public function test_the_limit_of_100_reports_applies_per_type(): void
    {
        $mensual = $this->reporte(['tipo' => SdpReport::TIPO_MENSUAL, 'periodo' => '2020-01-01']);

        foreach (range(1, 101) as $dias) {
            $this->reporte(['periodo' => today()->subDays($dias)->toDateString()]);
        }

        $this->actingAs($this->actingUser());

        $component = Livewire::test(Index::class);
        $this->assertCount(100, $component->viewData('reports'));

        $component->call('setTab', 'mensual');
        $this->assertSame([$mensual->id], $component->viewData('reports')->pluck('id')->all());
    }

    public function test_the_backlog_button_queues_a_single_job_and_polls_while_it_runs(): void
    {
        Queue::fake();
        $user = $this->actingUser();
        $this->actingAs($user);

        $component = Livewire::test(Index::class)
            ->assertDontSeeHtml('wire:click="generarBacklog"')
            ->call('setTab', 'backlog')
            ->assertSee('Generar backlog actual')
            ->assertSee('El estado de cada ticket es el actual')
            ->assertDontSeeHtml('wire:poll')
            ->call('generarBacklog')
            ->assertSee('Generando…')
            ->assertSeeHtml('wire:poll.5s')
            ->call('generarBacklog')
            ->assertSee('Ya hay un backlog generándose');

        Queue::assertPushed(GenerarBacklogReporte::class, 1);
        Queue::assertPushed(GenerarBacklogReporte::class, fn ($job) => $job->userId === $user->id);
        $this->assertTrue(GenerarBacklogReporte::enCurso());
    }

    public function test_generating_the_backlog_requires_the_screen_permission(): void
    {
        Queue::fake();
        $this->actingAs(User::factory()->create(['is_active' => true]));
        Screen::create([
            'module' => 'MesaServicio', 'group_label' => 'Mesa de Servicio', 'name' => 'Reportes',
            'slug' => 'mesaservicio-reportes', 'route_name' => 'mesaservicio.reportes.index',
            'permission_name' => 'screens.mesaservicio-reportes.manage', 'icon' => 'document-arrow-down', 'order' => 3,
        ]);

        Livewire::test(Index::class)->call('generarBacklog')->assertForbidden();

        Queue::assertNothingPushed();
    }

    public function test_it_downloads_the_stored_excel_file(): void
    {
        Storage::fake('local');

        $report = $this->reporte();
        Storage::disk('local')->put($report->ruta_archivo, 'contenido-de-prueba');

        $this->actingAs($this->actingUser());

        Livewire::test(Index::class)
            ->call('download', $report->id)
            ->assertFileDownloaded($report->downloadFilename());
    }

    public function test_it_shows_the_help_button_with_its_pdf_route(): void
    {
        $this->actingAs($this->actingUser());

        Livewire::test(Index::class)
            ->assertSee(route('mesaservicio.ayuda.pdf', 'reportes'), escape: false);
    }

    public function test_downloading_a_report_whose_file_is_missing_aborts_with_404(): void
    {
        Storage::fake('local');

        $report = $this->reporte();

        $this->actingAs($this->actingUser());

        Livewire::test(Index::class)
            ->call('download', $report->id)
            ->assertStatus(404);
    }
}
