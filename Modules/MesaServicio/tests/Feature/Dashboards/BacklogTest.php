<?php

namespace Modules\MesaServicio\Tests\Feature\Dashboards;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Livewire\Livewire;
use Modules\MesaServicio\Livewire\Dashboards\Backlog;
use Modules\MesaServicio\Models\GrupoAnalitico;
use Modules\MesaServicio\Models\SdpTechnician;
use Modules\MesaServicio\Models\SdpTicket;
use Modules\MesaServicio\Models\SdpTicketStatus;
use PhpOffice\PhpSpreadsheet\IOFactory;
use Tests\TestCase;

class BacklogTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(Carbon::parse('2026-12-23 10:00:00', 'America/Mexico_City'));
    }

    private function estado(string $tipo): SdpTicketStatus
    {
        return SdpTicketStatus::create([
            'sdp_id' => fake()->unique()->randomNumber(9), 'nombre' => "Estado {$tipo}", 'tipo' => $tipo, 'activo' => true,
        ]);
    }

    private function ticket(string $creadoMexico, SdpTicketStatus $estado, array $attributes = []): void
    {
        SdpTicket::create(array_merge([
            'sdp_id' => (string) fake()->unique()->randomNumber(9),
            'asunto' => 'Ticket de prueba',
            'created_time' => Carbon::parse($creadoMexico, 'America/Mexico_City')->utc(),
            'sdp_ticket_status_id' => $estado->id,
            'estado_nombre' => $estado->nombre,
        ], $attributes));
    }

    public function test_it_measures_age_of_pending_tickets_up_to_yesterday(): void
    {
        $abierto = $this->estado(SdpTicketStatus::TIPO_EN_CURSO);
        $grupo = GrupoAnalitico::create(['nombre' => 'Aplicativos', 'activo' => true]);
        $tecnico = SdpTechnician::create(['sdp_id' => '1', 'nombre' => 'Ana Pérez', 'grupo_analitico_id' => $grupo->id]);

        $this->ticket('2026-12-12 09:00:00', $abierto, ['sdp_technician_id' => $tecnico->id, 'categoria' => 'Oracle', 'departamento' => 'Finanzas']);
        $this->ticket('2026-12-22 23:30:00', $abierto);
        // Creado hoy: todavía no es backlog.
        $this->ticket('2026-12-23 08:00:00', $abierto);
        $this->ticket('2026-12-01 09:00:00', $this->estado(SdpTicketStatus::TIPO_COMPLETADO));

        Livewire::test(Backlog::class)
            ->assertViewHas('total', 2)
            ->assertViewHas('minimo', 0)
            ->assertViewHas('maximo', 10)
            ->assertViewHas('promedio', 5)
            ->assertViewHas('graficas', fn (array $g) => $g['tecnicos']['option']['yAxis']['data'] === ['Ana Pérez']
                && $g['temas']['option']['yAxis']['data'] === ['Oracle']
                && $g['departamentos']['option']['yAxis']['data'] === ['Finanzas']
                && in_array('Sin grupo analítico', $g['grupos']['option']['yAxis']['data'], true)
                && in_array('Aplicativos', $g['grupos']['option']['yAxis']['data'], true));
    }

    public function test_filters_apply_to_indicators_charts_and_detail(): void
    {
        $abierto = $this->estado(SdpTicketStatus::TIPO_EN_CURSO);
        $grupo = GrupoAnalitico::create(['nombre' => 'Aplicativos', 'activo' => true]);
        $tecnico = SdpTechnician::create(['sdp_id' => '1', 'nombre' => 'Ana Pérez', 'grupo_analitico_id' => $grupo->id]);

        $this->ticket('2025-06-01 09:00:00', $abierto, ['asunto' => 'Falla vieja', 'sdp_technician_id' => $tecnico->id, 'departamento' => 'Finanzas']);
        $this->ticket('2026-12-01 09:00:00', $abierto, ['asunto' => 'Falla reciente']);

        Livewire::test(Backlog::class)
            ->assertViewHas('total', 2)
            ->set('grupo', 'Aplicativos')
            ->assertViewHas('total', 1)
            ->assertSee('Falla vieja')
            ->assertDontSee('Falla reciente')
            ->call('limpiarFiltros')
            ->set('anio', '2026')
            ->assertSee('Falla reciente')
            ->assertDontSee('Falla vieja')
            ->set('tecnico', 'Ana Pérez')
            ->assertViewHas('total', 0)
            ->assertSee('coincide con los filtros')
            ->call('limpiarFiltros')
            ->set('departamento', Backlog::SIN_DATO)
            ->assertViewHas('total', 1)
            ->assertSee('Falla reciente')
            ->set('departamento', 'Finanzas')
            ->assertViewHas('graficas', fn (array $g) => $g['tecnicos']['option']['yAxis']['data'] === ['Ana Pérez']);
    }

    public function test_it_downloads_the_filtered_detail_as_excel(): void
    {
        $abierto = $this->estado(SdpTicketStatus::TIPO_EN_CURSO);

        $this->ticket('2025-06-01 09:00:00', $abierto, ['asunto' => 'Falla vieja']);
        $this->ticket('2026-12-12 09:00:00', $abierto, ['asunto' => '=1+1']);

        $componente = Livewire::test(Backlog::class)
            ->set('anio', '2026')
            ->call('exportarExcel')
            ->assertFileDownloaded('backlog-2026-12-22.xlsx');

        $ruta = tempnam(sys_get_temp_dir(), 'backlog');
        file_put_contents($ruta, base64_decode($componente->effects['download']['content']));
        $filas = IOFactory::load($ruta)->getActiveSheet()->toArray(null, false, false);
        unlink($ruta);

        $this->assertCount(2, $filas);
        // Un asunto que empieza con "=" se guarda como texto, no como fórmula.
        $this->assertSame('=1+1', $filas[1][1]);
        $this->assertEquals(10, $filas[1][8]);
    }

    public function test_it_shows_an_empty_state_without_backlog(): void
    {
        Livewire::test(Backlog::class)->assertSee('Sin backlog');
    }

    public function test_clicking_a_chart_bar_filters_and_a_second_click_clears_it(): void
    {
        $abierto = $this->estado(SdpTicketStatus::TIPO_EN_CURSO);

        $this->ticket('2026-12-01 09:00:00', $abierto, ['categoria' => 'Oracle']);
        $this->ticket('2026-12-02 09:00:00', $abierto, ['categoria' => 'Software']);

        Livewire::test(Backlog::class)
            ->call('filtrarPorGrafica', 'temas', 'Oracle')
            ->assertSet('categoria', 'Oracle')
            ->assertViewHas('total', 1)
            ->call('filtrarPorGrafica', 'temas', 'Oracle')
            ->assertSet('categoria', '')
            ->assertViewHas('total', 2)
            ->call('filtrarPorGrafica', 'grupos', 'Sin grupo analítico')
            ->assertSet('grupo', 'Sin grupo analítico')
            ->assertViewHas('total', 2);
    }
}
