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

    public function test_it_shows_an_empty_state_without_backlog(): void
    {
        Livewire::test(Backlog::class)->assertSee('Sin backlog');
    }
}
