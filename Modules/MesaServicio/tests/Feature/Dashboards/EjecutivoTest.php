<?php

namespace Modules\MesaServicio\Tests\Feature\Dashboards;

use App\Models\Screen;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Modules\MesaServicio\Livewire\Dashboards\Ejecutivo;
use Modules\MesaServicio\Models\SdpSlaDefinition;
use Modules\MesaServicio\Models\SdpTicket;
use Modules\MesaServicio\Models\SdpTicketStatus;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class EjecutivoTest extends TestCase
{
    use RefreshDatabase;

    private function actingUser(): User
    {
        $screen = Screen::create([
            'module' => 'MesaServicio',
            'group_label' => 'Dashboards',
            'name' => 'Dashboard Ejecutivo',
            'slug' => 'mesaservicio-dashboard-ejecutivo',
            'route_name' => 'mesaservicio.dashboards.ejecutivo',
            'permission_name' => 'screens.mesaservicio-dashboard-ejecutivo.manage',
            'icon' => 'presentation-chart-line',
            'order' => 7,
        ]);

        $role = Role::findOrCreate('Rol Dashboard Ejecutivo test', 'web');
        $role->givePermissionTo($screen->permission_name);

        $user = User::factory()->create(['is_active' => true]);
        $user->assignRole($role);

        return $user;
    }

    private function estado(string $tipo): SdpTicketStatus
    {
        return SdpTicketStatus::create([
            'sdp_id' => fake()->unique()->randomNumber(9),
            'nombre' => $tipo === SdpTicketStatus::TIPO_COMPLETADO ? 'Completado' : 'Abierto',
            'tipo' => $tipo,
            'activo' => true,
        ]);
    }

    public function test_route_requires_the_screen_permission(): void
    {
        $user = User::factory()->create(['is_active' => true]);

        $this->actingAs($user)->get('/mesa-servicio/dashboards/ejecutivo')->assertForbidden();
    }

    public function test_a_user_with_the_permission_can_see_the_screen(): void
    {
        $this->actingAs($this->actingUser());

        $this->get('/mesa-servicio/dashboards/ejecutivo')->assertOk();

        Livewire::test(Ejecutivo::class)->assertOk();
    }

    public function test_it_shows_the_help_button_with_its_pdf_route(): void
    {
        $this->actingAs($this->actingUser());

        Livewire::test(Ejecutivo::class)
            ->assertSee(route('mesaservicio.ayuda.pdf', 'dashboard-ejecutivo'), escape: false);
    }

    public function test_it_defaults_the_date_range_to_year_to_date(): void
    {
        $this->actingAs($this->actingUser());

        Livewire::test(Ejecutivo::class)
            ->assertSet('desde', now('America/Mexico_City')->startOfYear()->toDateString())
            ->assertSet('hasta', now('America/Mexico_City')->toDateString());
    }

    public function test_it_counts_total_tickets_and_completados_in_the_range(): void
    {
        $completado = $this->estado(SdpTicketStatus::TIPO_COMPLETADO);
        $enCurso = $this->estado(SdpTicketStatus::TIPO_EN_CURSO);

        SdpTicket::create(['sdp_id' => 'tk-1', 'asunto' => 'A', 'created_time' => now()->subDays(5), 'sdp_ticket_status_id' => $completado->id]);
        SdpTicket::create(['sdp_id' => 'tk-2', 'asunto' => 'B', 'created_time' => now()->subDays(4), 'sdp_ticket_status_id' => $enCurso->id]);
        // Fuera del rango (antes del inicio de año).
        SdpTicket::create(['sdp_id' => 'tk-3', 'asunto' => 'C', 'created_time' => now()->subYears(2), 'sdp_ticket_status_id' => $completado->id]);

        $this->actingAs($this->actingUser());

        Livewire::test(Ejecutivo::class)
            ->assertViewHas('totalTickets', 2)
            ->assertViewHas('completados', 1);
    }

    public function test_total_tickets_includes_combinados_but_sla_pct_excludes_them(): void
    {
        SdpSlaDefinition::create([
            'nombre' => 'Default', 'prioridad' => null,
            'tiempo_resolucion_minutos' => 60, 'activo' => true,
        ]);

        // Cumple SLA, no combinado.
        SdpTicket::create([
            'sdp_id' => 'tk-1', 'asunto' => 'A', 'created_time' => now()->subDays(10),
            'resolved_time' => now()->subDays(10)->addMinutes(30),
        ]);
        // No cumple SLA, no combinado.
        SdpTicket::create([
            'sdp_id' => 'tk-2', 'asunto' => 'B', 'created_time' => now()->subDays(9),
            'resolved_time' => now()->subDays(9)->addMinutes(120),
        ]);
        // Combinado — cuenta en el total, pero se excluye del cálculo de SLA
        // aunque "cumpliría" de sobra (resuelto en 5 min).
        SdpTicket::create([
            'sdp_id' => 'tk-3', 'asunto' => 'C', 'created_time' => now()->subDays(8),
            'resolved_time' => now()->subDays(8)->addMinutes(5),
            'combinado_con_display_id' => '9999',
        ]);

        $this->actingAs($this->actingUser());

        $component = Livewire::test(Ejecutivo::class)
            ->assertViewHas('totalTickets', 3)
            ->assertViewHas('combinados', 1);

        // Solo tk-1 y tk-2 son evaluables: 1 de 2 cumple = 50%.
        $this->assertSame(50.0, $component->viewData('pctSlaCumplido'));
    }

    public function test_it_calculates_the_median_resolution_time_in_hours(): void
    {
        SdpTicket::create(['sdp_id' => 'tk-1', 'asunto' => 'A', 'created_time' => now()->subDays(10), 'resolved_time' => now()->subDays(10)->addHours(2)]);
        SdpTicket::create(['sdp_id' => 'tk-2', 'asunto' => 'B', 'created_time' => now()->subDays(9), 'resolved_time' => now()->subDays(9)->addHours(4)]);
        SdpTicket::create(['sdp_id' => 'tk-3', 'asunto' => 'C', 'created_time' => now()->subDays(8), 'resolved_time' => now()->subDays(8)->addHours(6)]);

        $this->actingAs($this->actingUser());

        Livewire::test(Ejecutivo::class)->assertViewHas('medianaResolucionHoras', 4.0);
    }

    public function test_it_counts_tickets_by_tipo_solicitud(): void
    {
        SdpTicket::create(['sdp_id' => 'tk-1', 'asunto' => 'A', 'created_time' => now(), 'tipo_solicitud' => 'Incidente']);
        SdpTicket::create(['sdp_id' => 'tk-2', 'asunto' => 'B', 'created_time' => now(), 'tipo_solicitud' => 'Incidente']);
        SdpTicket::create(['sdp_id' => 'tk-3', 'asunto' => 'C', 'created_time' => now(), 'tipo_solicitud' => 'Solicitud']);
        SdpTicket::create(['sdp_id' => 'tk-4', 'asunto' => 'D', 'created_time' => now(), 'tipo_solicitud' => 'Requerimiento']);

        $this->actingAs($this->actingUser());

        Livewire::test(Ejecutivo::class)
            ->assertViewHas('incidentes', 2)
            ->assertViewHas('solicitudes', 1)
            ->assertViewHas('requerimientos', 1);
    }

    public function test_nivel_distribucion_groups_null_as_sin_nivel(): void
    {
        SdpTicket::create(['sdp_id' => 'tk-1', 'asunto' => 'A', 'created_time' => now(), 'nivel' => '1. Mesa de Ayuda']);
        SdpTicket::create(['sdp_id' => 'tk-2', 'asunto' => 'B', 'created_time' => now(), 'nivel' => '1. Mesa de Ayuda']);
        SdpTicket::create(['sdp_id' => 'tk-3', 'asunto' => 'C', 'created_time' => now(), 'nivel' => null]);

        $this->actingAs($this->actingUser());

        $component = Livewire::test(Ejecutivo::class);
        $distribucion = $component->viewData('nivelDistribucion')->keyBy('etiqueta');

        $this->assertSame(2, $distribucion['1. Mesa de Ayuda']['total']);
        $this->assertSame(1, $distribucion['Sin nivel']['total']);

        $component->assertSee('Sin nivel');
    }

    public function test_hallazgos_reports_the_dominant_category_and_combinados_percentage(): void
    {
        SdpTicket::create(['sdp_id' => 'tk-1', 'asunto' => 'A', 'created_time' => now(), 'categoria' => 'Hardware']);
        SdpTicket::create(['sdp_id' => 'tk-2', 'asunto' => 'B', 'created_time' => now(), 'categoria' => 'Hardware']);
        SdpTicket::create(['sdp_id' => 'tk-3', 'asunto' => 'C', 'created_time' => now(), 'categoria' => 'Hardware']);
        SdpTicket::create(['sdp_id' => 'tk-4', 'asunto' => 'D', 'created_time' => now(), 'categoria' => 'Software', 'combinado_con_display_id' => '9999']);

        $this->actingAs($this->actingUser());

        $component = Livewire::test(Ejecutivo::class);
        $hallazgos = collect($component->viewData('hallazgos'));

        $this->assertTrue($hallazgos->contains(fn (array $h) => str_contains($h['texto'], 'Hardware') && str_contains($h['texto'], '75%')));
        $this->assertTrue($hallazgos->contains(fn (array $h) => $h['titulo'] === 'Tickets combinados' && str_contains($h['texto'], '25%')));
    }

    public function test_hallazgos_omits_rules_that_do_not_apply_to_a_short_range(): void
    {
        SdpTicket::create(['sdp_id' => 'tk-1', 'asunto' => 'A', 'created_time' => now()]);

        $this->actingAs($this->actingUser());

        $component = Livewire::test(Ejecutivo::class)
            ->set('desde', now()->toDateString())
            ->set('hasta', now()->toDateString());

        $hallazgos = collect($component->viewData('hallazgos'));

        // Rango de un solo día: ningún hallazgo de "mes con más tickets" ni
        // de mejor/peor mes de SLA debe aparecer (requieren 2+ meses).
        $this->assertFalse($hallazgos->contains(fn (array $h) => $h['titulo'] === 'Mes con más tickets creados'));
        $this->assertFalse($hallazgos->contains(fn (array $h) => $h['titulo'] === 'Mejor mes de cumplimiento de SLA'));
    }

    public function test_resumen_mensual_includes_a_recalculated_total_row(): void
    {
        $completado = $this->estado(SdpTicketStatus::TIPO_COMPLETADO);

        SdpTicket::create(['sdp_id' => 'tk-1', 'asunto' => 'A', 'created_time' => now()->subMonth(), 'sdp_ticket_status_id' => $completado->id]);
        SdpTicket::create(['sdp_id' => 'tk-2', 'asunto' => 'B', 'created_time' => now(), 'sdp_ticket_status_id' => $completado->id]);
        SdpTicket::create(['sdp_id' => 'tk-3', 'asunto' => 'C', 'created_time' => now()]);

        $this->actingAs($this->actingUser());

        $component = Livewire::test(Ejecutivo::class);
        $resumen = $component->viewData('resumenMensual');

        $filaTotal = $resumen->firstWhere('esTotal', true);

        $this->assertNotNull($filaTotal);
        $this->assertSame('Total', $filaTotal['etiqueta']);
        $this->assertSame(3, $filaTotal['total']);
        $this->assertSame(2, $filaTotal['completados']);

        $component->assertSee('Total');
    }

    public function test_date_range_filters_out_tickets_outside_the_range(): void
    {
        SdpTicket::create(['sdp_id' => 'tk-1', 'asunto' => 'Dentro', 'created_time' => now()]);
        SdpTicket::create(['sdp_id' => 'tk-2', 'asunto' => 'Fuera', 'created_time' => now()->subYears(3)]);

        $this->actingAs($this->actingUser());

        Livewire::test(Ejecutivo::class)
            ->set('desde', now()->startOfMonth()->toDateString())
            ->set('hasta', now()->toDateString())
            ->assertViewHas('totalTickets', 1);
    }

    public function test_it_defaults_mes_to_todo_el_anio_and_ejercicio_to_the_current_year(): void
    {
        $this->actingAs($this->actingUser());

        Livewire::test(Ejecutivo::class)
            ->assertSet('mes', null)
            ->assertSet('ejercicio', now()->year);
    }

    public function test_changing_mes_and_ejercicio_acota_al_mes_elegido(): void
    {
        SdpTicket::create(['sdp_id' => 'tk-1', 'asunto' => 'Dentro del mes', 'created_time' => now()->subMonth()->startOfMonth()->addDays(3)]);
        SdpTicket::create(['sdp_id' => 'tk-2', 'asunto' => 'Mes actual', 'created_time' => now()]);
        SdpTicket::create(['sdp_id' => 'tk-3', 'asunto' => 'Otro año', 'created_time' => now()->subMonth()->subYear()]);

        $this->actingAs($this->actingUser());

        $mesPasado = now()->subMonth();

        Livewire::test(Ejecutivo::class)
            ->set('mes', $mesPasado->month)
            ->set('ejercicio', $mesPasado->year)
            ->assertSet('desde', $mesPasado->copy()->startOfMonth()->toDateString())
            ->assertSet('hasta', $mesPasado->copy()->endOfMonth()->toDateString())
            ->assertViewHas('totalTickets', 1);
    }

    public function test_changing_ejercicio_with_mes_todo_el_anio_acota_al_anio_calendario_completo(): void
    {
        SdpTicket::create(['sdp_id' => 'tk-1', 'asunto' => 'Enero de este año', 'created_time' => now('America/Mexico_City')->startOfYear()->utc()]);
        SdpTicket::create(['sdp_id' => 'tk-2', 'asunto' => 'Diciembre de este año', 'created_time' => now('America/Mexico_City')->endOfYear()->utc()]);
        SdpTicket::create(['sdp_id' => 'tk-3', 'asunto' => 'Año pasado', 'created_time' => now()->subYear()]);

        $this->actingAs($this->actingUser());

        Livewire::test(Ejecutivo::class)
            ->set('ejercicio', now()->year)
            ->assertViewHas('totalTickets', 2);
    }

    public function test_resumen_periodo_reflects_desde_hasta_regardless_of_how_they_were_set(): void
    {
        $this->actingAs($this->actingUser());

        Livewire::test(Ejecutivo::class)
            ->set('mes', 9)
            ->set('ejercicio', 2026)
            ->assertViewHas('resumenPeriodo', \Carbon\Carbon::create(2026, 9, 1)->translatedFormat('j M Y').' – '.\Carbon\Carbon::create(2026, 9, 30)->translatedFormat('j M Y'));

        Livewire::test(Ejecutivo::class)
            ->set('ejercicio', 2026)
            ->assertViewHas('resumenPeriodo', \Carbon\Carbon::create(2026, 1, 1)->translatedFormat('j M Y').' – '.\Carbon\Carbon::create(2026, 12, 31)->translatedFormat('j M Y'));
    }

    public function test_aplicar_filtro_dispatches_the_close_event_for_the_slide_over(): void
    {
        $this->actingAs($this->actingUser());

        Livewire::test(Ejecutivo::class)
            ->call('aplicarFiltro')
            ->assertDispatched('close-filtros-periodo');
    }

    public function test_clicking_a_categoria_filters_the_whole_dashboard_by_it(): void
    {
        SdpTicket::create(['sdp_id' => 'tk-1', 'asunto' => 'A', 'created_time' => now(), 'categoria' => 'Oracle']);
        SdpTicket::create(['sdp_id' => 'tk-2', 'asunto' => 'B', 'created_time' => now(), 'categoria' => 'Oracle']);
        SdpTicket::create(['sdp_id' => 'tk-3', 'asunto' => 'C', 'created_time' => now(), 'categoria' => 'Hardware']);

        $this->actingAs($this->actingUser());

        Livewire::test(Ejecutivo::class)
            ->assertViewHas('totalTickets', 3)
            ->call('seleccionarCategoria', 'Oracle')
            ->assertSet('categoriaFiltro', 'Oracle')
            ->assertViewHas('totalTickets', 2);
    }

    public function test_clicking_sin_categoria_filters_by_the_real_null_value(): void
    {
        SdpTicket::create(['sdp_id' => 'tk-1', 'asunto' => 'A', 'created_time' => now(), 'categoria' => null]);
        SdpTicket::create(['sdp_id' => 'tk-2', 'asunto' => 'B', 'created_time' => now(), 'categoria' => 'Hardware']);

        $this->actingAs($this->actingUser());

        Livewire::test(Ejecutivo::class)
            ->call('seleccionarCategoria', 'Sin categoría')
            ->assertViewHas('totalTickets', 1);
    }

    public function test_combining_categoria_and_departamento_filters_apply_as_and(): void
    {
        SdpTicket::create(['sdp_id' => 'tk-1', 'asunto' => 'A', 'created_time' => now(), 'categoria' => 'Oracle', 'departamento' => 'Finanzas']);
        SdpTicket::create(['sdp_id' => 'tk-2', 'asunto' => 'B', 'created_time' => now(), 'categoria' => 'Oracle', 'departamento' => 'Ventas']);
        SdpTicket::create(['sdp_id' => 'tk-3', 'asunto' => 'C', 'created_time' => now(), 'categoria' => 'Hardware', 'departamento' => 'Finanzas']);

        $this->actingAs($this->actingUser());

        $component = Livewire::test(Ejecutivo::class)
            ->call('seleccionarCategoria', 'Oracle')
            ->assertViewHas('totalTickets', 2);

        $component->call('seleccionarDepartamento', 'Finanzas')
            ->assertViewHas('totalTickets', 1);
    }

    public function test_clicking_the_same_categoria_twice_toggles_the_filter_off(): void
    {
        SdpTicket::create(['sdp_id' => 'tk-1', 'asunto' => 'A', 'created_time' => now(), 'categoria' => 'Oracle']);
        SdpTicket::create(['sdp_id' => 'tk-2', 'asunto' => 'B', 'created_time' => now(), 'categoria' => 'Hardware']);

        $this->actingAs($this->actingUser());

        Livewire::test(Ejecutivo::class)
            ->call('seleccionarCategoria', 'Oracle')
            ->assertSet('categoriaFiltro', 'Oracle')
            ->call('seleccionarCategoria', 'Oracle')
            ->assertSet('categoriaFiltro', null)
            ->assertViewHas('totalTickets', 2);
    }

    public function test_clicking_otras_is_ignored(): void
    {
        SdpTicket::create(['sdp_id' => 'tk-1', 'asunto' => 'A', 'created_time' => now(), 'categoria' => 'Oracle']);
        SdpTicket::create(['sdp_id' => 'tk-2', 'asunto' => 'B', 'created_time' => now(), 'categoria' => 'Hardware']);

        $this->actingAs($this->actingUser());

        Livewire::test(Ejecutivo::class)
            ->call('seleccionarCategoria', 'Otras')
            ->assertSet('categoriaFiltro', null)
            ->assertViewHas('totalTickets', 2);
    }

    public function test_clicking_a_tipo_solicitud_kpi_or_stacked_chart_series_filters_by_it(): void
    {
        SdpTicket::create(['sdp_id' => 'tk-1', 'asunto' => 'A', 'created_time' => now(), 'tipo_solicitud' => 'Incidente']);
        SdpTicket::create(['sdp_id' => 'tk-2', 'asunto' => 'B', 'created_time' => now(), 'tipo_solicitud' => 'Solicitud']);

        $this->actingAs($this->actingUser());

        Livewire::test(Ejecutivo::class)
            ->call('seleccionarTipoSolicitud', 'Incidente')
            ->assertSet('tipoSolicitudFiltro', 'Incidente')
            ->assertViewHas('totalTickets', 1);
    }

    public function test_limpiar_filtros_seleccion_resets_the_three_click_filters_without_touching_the_period(): void
    {
        $this->actingAs($this->actingUser());

        Livewire::test(Ejecutivo::class)
            ->set('desde', now()->subMonth()->toDateString())
            ->call('seleccionarCategoria', 'Oracle')
            ->call('seleccionarDepartamento', 'Finanzas')
            ->call('seleccionarTipoSolicitud', 'Incidente')
            ->call('limpiarFiltrosSeleccion')
            ->assertSet('categoriaFiltro', null)
            ->assertSet('departamentoFiltro', null)
            ->assertSet('tipoSolicitudFiltro', null)
            ->assertSet('desde', now()->subMonth()->toDateString());
    }

    public function test_active_click_filters_are_shown_as_removable_chips(): void
    {
        $this->actingAs($this->actingUser());

        Livewire::test(Ejecutivo::class)
            ->call('seleccionarCategoria', 'Oracle')
            ->assertSee('Categoría: Oracle')
            ->assertSee('Limpiar filtros');
    }

    public function test_granularidad_defaults_to_mes_for_the_year_to_date_range(): void
    {
        $this->actingAs($this->actingUser());

        // Rango por defecto (año a la fecha) siempre es más de 31 días
        // salvo el 1 de enero — suficiente para asumir granularidad de mes.
        Livewire::test(Ejecutivo::class)
            ->assertViewHas('granularidadTexto', 'por mes');
    }

    public function test_granularidad_switches_to_dia_for_a_range_of_a_month_or_less(): void
    {
        SdpTicket::create(['sdp_id' => 'tk-1', 'asunto' => 'A', 'created_time' => '2026-03-02 10:00:00']);
        SdpTicket::create(['sdp_id' => 'tk-2', 'asunto' => 'B', 'created_time' => '2026-03-05 10:00:00']);

        $this->actingAs($this->actingUser());

        $component = Livewire::test(Ejecutivo::class)
            ->set('desde', '2026-03-01')
            ->set('hasta', '2026-03-10')
            ->assertViewHas('granularidadTexto', 'por día');

        // Con granularidad de día, los 2 tickets (días distintos) generan 2
        // puntos en la tendencia, no 1 (que sería el caso si siguiera
        // agrupando por mes).
        $this->assertCount(2, $component->viewData('tendenciaOption')['xAxis']['data']);
    }

    public function test_granularidad_switches_to_hora_for_a_single_day_range(): void
    {
        SdpTicket::create(['sdp_id' => 'tk-1', 'asunto' => 'A', 'created_time' => '2026-03-02 14:00:00']);
        SdpTicket::create(['sdp_id' => 'tk-2', 'asunto' => 'B', 'created_time' => '2026-03-02 20:00:00']);

        $this->actingAs($this->actingUser());

        $component = Livewire::test(Ejecutivo::class)
            ->set('desde', '2026-03-02')
            ->set('hasta', '2026-03-02')
            ->assertViewHas('granularidadTexto', 'por hora');

        $tendencia = $component->viewData('tendenciaOption');

        // 2 tickets en horas distintas del mismo día → 2 puntos, etiquetados
        // como hora (formato "H:00"), no como día ni mes.
        $this->assertCount(2, $tendencia['xAxis']['data']);
        $this->assertContains('08:00', $tendencia['xAxis']['data']);
        $this->assertContains('14:00', $tendencia['xAxis']['data']);
    }

    public function test_periods_and_range_limits_follow_mexico_time(): void
    {
        // 31 de marzo 23:30 y 1 de abril 00:30 en México; ambos son abril en UTC.
        SdpTicket::create(['sdp_id' => 'tk-1', 'asunto' => 'Marzo', 'created_time' => '2026-04-01 05:30:00']);
        SdpTicket::create(['sdp_id' => 'tk-2', 'asunto' => 'Abril', 'created_time' => '2026-04-01 06:30:00']);

        $this->actingAs($this->actingUser());

        $component = Livewire::test(Ejecutivo::class)
            ->set('desde', '2026-03-01')
            ->set('hasta', '2026-03-31')
            ->assertViewHas('totalTickets', 1);

        $component->set('hasta', '2026-04-30')
            ->assertViewHas('totalTickets', 2)
            ->call('seleccionarPeriodo', '2026-03')
            ->assertViewHas('totalTickets', 1);
    }

    public function test_periodo_filtro_texto_shows_anio_for_a_full_or_year_to_date_range(): void
    {
        $this->actingAs($this->actingUser());

        // Por defecto (año a la fecha) sin tocar ningún control.
        Livewire::test(Ejecutivo::class)
            ->assertViewHas('periodoFiltroTexto', 'Año: '.now()->year);

        // Año completo (1 ene - 31 dic) vía el atajo "Todo el año".
        Livewire::test(Ejecutivo::class)
            ->set('ejercicio', 2026)
            ->assertViewHas('periodoFiltroTexto', 'Año: 2026');
    }

    public function test_periodo_filtro_texto_shows_mes_for_a_full_month_range(): void
    {
        $this->actingAs($this->actingUser());

        Livewire::test(Ejecutivo::class)
            ->set('mes', 9)
            ->set('ejercicio', 2026)
            ->assertViewHas('periodoFiltroTexto', 'Mes: Septiembre de 2026');
    }

    public function test_periodo_filtro_texto_shows_dia_for_a_single_day_range(): void
    {
        $this->actingAs($this->actingUser());

        Livewire::test(Ejecutivo::class)
            ->set('desde', '2026-09-10')
            ->set('hasta', '2026-09-10')
            ->assertViewHas('periodoFiltroTexto', 'Día: 10 de septiembre de 2026');
    }

    public function test_periodo_filtro_texto_falls_back_to_the_raw_range_for_a_custom_span(): void
    {
        $this->actingAs($this->actingUser());

        Livewire::test(Ejecutivo::class)
            ->set('desde', '2026-03-15')
            ->set('hasta', '2026-04-20')
            ->assertViewHas(
                'periodoFiltroTexto',
                'Periodo: '.\Carbon\Carbon::create(2026, 3, 15)->translatedFormat('j M Y').' – '.\Carbon\Carbon::create(2026, 4, 20)->translatedFormat('j M Y')
            );
    }

    /** En producción, hidratar un modelo por ticket agotaba el memory_limit. */
    public function test_the_summary_tab_does_not_hydrate_one_model_per_ticket(): void
    {
        $this->actingAs($this->actingUser());

        SdpTicket::create([
            'sdp_id' => '1',
            'display_id' => '1',
            'asunto' => 'Prueba',
            'estado_nombre' => 'Completado',
            'sdp_ticket_status_id' => $this->estado(SdpTicketStatus::TIPO_COMPLETADO)->id,
            'created_time' => now(),
        ]);

        $hidratados = 0;
        SdpTicket::retrieved(function () use (&$hidratados) {
            $hidratados++;
        });

        Livewire::test(Ejecutivo::class)
            ->assertViewHas('totalTickets', 1)
            ->assertViewHas('completados', 1);

        $this->assertSame(0, $hidratados);
    }

    public function test_the_trend_chart_compares_with_the_same_period_of_the_previous_year(): void
    {
        $this->travelTo('2026-03-20 12:00:00');

        foreach (['2026-01-10', '2026-03-05', '2025-01-15', '2025-01-20', '2025-02-10', '2025-12-01'] as $i => $fecha) {
            SdpTicket::create(['sdp_id' => "tk-{$i}", 'asunto' => 'A', 'created_time' => "{$fecha} 09:00:00"]);
        }

        $this->actingAs($this->actingUser());

        $component = Livewire::test(Ejecutivo::class)->assertViewHas('tendenciaComparada', '2025');
        $series = $component->viewData('tendenciaOption')['series'];

        // Ene, Feb y Mar: diciembre 2025 queda fuera de las mismas fechas.
        $this->assertSame(['2026', '2025'], array_column($series, 'name'));
        $this->assertSame(['bar', 'line'], array_column($series, 'type'));
        $this->assertSame([1, 0, 1], $series[0]['data']);
        $this->assertSame([2, 1, 0], array_column($series[1]['data'], 'value'));
    }

    public function test_clicking_elements_filters_the_whole_summary_tab(): void
    {
        $this->travelTo('2026-03-20 12:00:00');
        SdpSlaDefinition::create(['nombre' => 'General', 'tiempo_resolucion_minutos' => 60, 'activo' => true]);
        $completado = $this->estado(SdpTicketStatus::TIPO_COMPLETADO);

        SdpTicket::create(['sdp_id' => 'a', 'asunto' => 'A', 'created_time' => '2026-01-10 09:00:00', 'resolved_time' => '2026-01-10 09:30:00', 'nivel' => '1. Mesa', 'categoria' => 'Oracle', 'sdp_ticket_status_id' => $completado->id]);
        SdpTicket::create(['sdp_id' => 'b', 'asunto' => 'B', 'created_time' => '2026-03-05 09:00:00', 'resolved_time' => '2026-03-06 09:00:00', 'categoria' => 'Software']);
        SdpTicket::create(['sdp_id' => 'c', 'asunto' => 'C', 'created_time' => '2025-03-07 09:00:00', 'resolved_time' => '2025-03-09 09:00:00']);

        $this->actingAs($this->actingUser());

        $componente = Livewire::test(Ejecutivo::class)
            ->assertViewHas('totalTickets', 2)
            ->call('seleccionarPeriodo', '2026-03')
            ->assertViewHas('totalTickets', 1);

        // El mismo mes del año anterior.
        $this->assertSame([1], array_column($componente->viewData('tendenciaOption')['series'][1]['data'], 'value'));

        $componente->call('seleccionarPeriodo', '2026-03')
            ->assertViewHas('totalTickets', 2)
            ->call('seleccionarEstado', 'completados')
            ->assertViewHas('totalTickets', 1)
            ->call('seleccionarEstado', 'vencidos')
            ->assertViewHas('totalTickets', 1)
            ->assertViewHas('ticketsSlaVencidos', 1)
            ->call('limpiarFiltrosSeleccion')
            ->call('seleccionarNivel', 'Sin nivel')
            ->assertViewHas('totalTickets', 1)
            ->call('seleccionarNivel', '1. Mesa')
            ->assertViewHas('completados', 1)
            ->call('limpiarFiltrosSeleccion')
            ->call('seleccionarCelda', 'Oracle', '2026-01')
            ->assertSet('periodoFiltro', '2026-01')
            ->assertViewHas('totalTickets', 1)
            ->call('seleccionarCelda', 'Oracle', '2026-01')
            ->assertViewHas('totalTickets', 2)
            ->call('seleccionarPeriodo', '%')
            ->assertSet('periodoFiltro', null);
    }
}
