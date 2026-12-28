<?php

namespace Modules\MesaServicio\Livewire\Dashboards;

use Illuminate\Support\Collection;
use Livewire\Component;
use Modules\MesaServicio\Console\Commands\Concerns\GeneratesCierreReports;
use Modules\MesaServicio\Models\SdpReport;
use Modules\MesaServicio\Models\SdpTicket;

/**
 * Pestaña "Backlog" del Dashboard Ejecutivo: foto de todo lo pendiente
 * creado hasta el fin de ayer (hora de México), sin filtro de periodo.
 *
 * "Pendiente" es la misma definición del reporte de backlog en Excel
 * (ver GeneratesCierreReports::pendientes()), para que ambos cuadren.
 *
 * La antigüedad son días naturales entre la fecha de creación y ayer: un
 * ticket creado ayer tiene 0 días.
 */
class Backlog extends Component
{
    use GeneratesCierreReports;

    private const TOP = 5;

    private const TOP_DEPARTAMENTOS = 10;

    /**
     * Ranking de mayor a menor. Los tickets sin dato se cuentan aparte para
     * que "sin departamento" no ocupe un lugar del top.
     *
     * @param  Collection<int, SdpTicket>  $tickets
     * @return array{top: array<string, int>, sinDato: int}
     */
    private function ranking(Collection $tickets, callable $valor, int $limite): array
    {
        $conDato = $tickets->map($valor)->filter(fn (?string $v) => filled($v));

        return [
            'top' => $conDato->countBy()->sortDesc()->take($limite)->all(),
            'sinDato' => $tickets->count() - $conDato->count(),
        ];
    }

    private function notaSinDato(int $cantidad, string $dato): string
    {
        return $cantidad === 1
            ? "1 ticket sin {$dato} no entra en el ranking."
            : number_format($cantidad)." tickets sin {$dato} no entran en el ranking.";
    }

    /** Barra horizontal con la mayor arriba. */
    private function barras(array $conteos, string $token): array
    {
        $conteos = array_reverse($conteos, true);

        return [
            'tooltip' => ['trigger' => 'axis', 'axisPointer' => ['type' => 'shadow']],
            'grid' => ['left' => 4, 'right' => 48, 'top' => 4, 'bottom' => 4, 'containLabel' => true],
            'xAxis' => ['type' => 'value', 'show' => false],
            'yAxis' => [
                'type' => 'category',
                'data' => array_map('strval', array_keys($conteos)),
                'axisTick' => ['show' => false],
                'axisLabel' => ['width' => 230, 'overflow' => 'truncate'],
            ],
            'series' => [[
                'type' => 'bar',
                'barMaxWidth' => 26,
                'itemStyle' => ['color' => $token, 'borderRadius' => 4],
                'label' => ['show' => true, 'position' => 'right', 'fontWeight' => 'bold', 'color' => '#9ca3af', 'textBorderWidth' => 0],
                'data' => array_values($conteos),
            ]],
        ];
    }

    public function render()
    {
        $corte = now(SdpReport::ZONA_HORARIA)->subDay()->endOfDay();

        $tickets = $this->pendientes($corte->copy()->utc())
            ->select(['id', 'sdp_technician_id', 'categoria', 'departamento', 'created_time'])
            ->with(['technician:id,nombre,grupo_analitico_id', 'technician.grupoAnalitico:id,nombre'])
            ->get();

        $dias = $tickets->map(fn (SdpTicket $t) => (int) round(
            $t->created_time->copy()->setTimezone(SdpReport::ZONA_HORARIA)->startOfDay()
                ->diffInDays($corte->copy()->startOfDay())
        ));

        $grupos = $tickets->countBy(fn (SdpTicket $t) => $this->grupoAnaliticoDe($t))->sortDesc()->all();
        $tecnicos = $this->ranking($tickets, fn (SdpTicket $t) => $t->technician?->nombre, self::TOP);
        $temas = $this->ranking($tickets, fn (SdpTicket $t) => $t->categoria, self::TOP);
        $departamentos = $this->ranking($tickets, fn (SdpTicket $t) => $t->departamento, self::TOP_DEPARTAMENTOS);

        return view('mesaservicio::livewire.dashboards.backlog', [
            'corte' => $corte,
            'total' => $tickets->count(),
            'promedio' => $dias->avg(),
            'minimo' => $dias->min(),
            'maximo' => $dias->max(),
            'graficas' => [
                'grupos' => [
                    'titulo' => 'Tickets por grupo analítico',
                    'nota' => null,
                    'option' => $this->barras($grupos, '--color-chart-7'),
                    'alto' => max(220, count($grupos) * 34),
                ],
                'tecnicos' => [
                    'titulo' => 'Top 5 técnicos',
                    'nota' => $tecnicos['sinDato'] > 0 ? $this->notaSinDato($tecnicos['sinDato'], 'técnico asignado') : null,
                    'option' => $this->barras($tecnicos['top'], '--color-primary'),
                    'alto' => 220,
                ],
                'temas' => [
                    'titulo' => 'Top 5 temas (categoría)',
                    'nota' => $temas['sinDato'] > 0 ? $this->notaSinDato($temas['sinDato'], 'categoría') : null,
                    'option' => $this->barras($temas['top'], '--color-chart-4'),
                    'alto' => 220,
                ],
                'departamentos' => [
                    'titulo' => 'Departamentos con más backlog',
                    'nota' => $departamentos['sinDato'] > 0 ? $this->notaSinDato($departamentos['sinDato'], 'departamento') : null,
                    'option' => $this->barras($departamentos['top'], '--color-chart-13'),
                    'alto' => 340,
                ],
            ],
        ]);
    }
}
