<?php

namespace Modules\MesaServicio\Livewire\Dashboards;

use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Livewire\Component;
use Livewire\WithPagination;
use Modules\MesaServicio\Console\Commands\Concerns\GeneratesCierreReports;
use Modules\MesaServicio\Models\SdpReport;
use Modules\MesaServicio\Models\SdpTicket;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx as XlsxWriter;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Pestaña "Backlog" del Dashboard Ejecutivo: foto de todo lo pendiente
 * creado hasta el fin de ayer (hora de México), con filtros propios por grupo
 * analítico, año de creación, departamento y técnico que aplican a los KPIs,
 * las gráficas y el detalle. No usa el periodo de la pestaña Resumen.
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
    use WithPagination;

    private const TOP = 5;

    private const TOP_DEPARTAMENTOS = 10;

    private const POR_PAGINA = 25;

    /** Valor de filtro para los tickets que no tienen ese dato. */
    public const SIN_DATO = '__sin_dato__';

    /** Los filtros van vacíos cuando no acotan. */
    public string $grupo = '';

    public string $anio = '';

    public string $departamento = '';

    public string $tecnico = '';

    public string $categoria = '';

    /** Gráfica (llave en render()) => filtro que pone al hacer clic en una barra. */
    private const FILTRO_POR_GRAFICA = [
        'grupos' => 'grupo',
        'tecnicos' => 'tecnico',
        'temas' => 'categoria',
        'departamentos' => 'departamento',
    ];

    public function updated(string $propiedad): void
    {
        if (in_array($propiedad, ['grupo', 'anio', 'departamento', 'tecnico', 'categoria'], true)) {
            $this->resetPage();
        }
    }

    public function limpiarFiltros(): void
    {
        $this->reset('grupo', 'anio', 'departamento', 'tecnico', 'categoria');
        $this->resetPage();
    }

    /** Clic en una barra: filtra todo por ese valor; un segundo clic lo quita. */
    public function filtrarPorGrafica(string $grafica, string $valor): void
    {
        $filtro = self::FILTRO_POR_GRAFICA[$grafica] ?? null;

        if ($filtro === null) {
            return;
        }

        $this->{$filtro} = $this->{$filtro} === $valor ? '' : $valor;
        $this->resetPage();
    }

    /** Valor de cada filtro para un ticket, con la misma llave que usan los selects. */
    private function valoresDeFiltro(SdpTicket $ticket): array
    {
        return [
            'grupo' => $this->grupoAnaliticoDe($ticket),
            'anio' => (string) $ticket->created_time->copy()->setTimezone(SdpReport::ZONA_HORARIA)->year,
            'departamento' => filled($ticket->departamento) ? $ticket->departamento : self::SIN_DATO,
            'tecnico' => $ticket->technician?->nombre ?? self::SIN_DATO,
            'categoria' => filled($ticket->categoria) ? $ticket->categoria : self::SIN_DATO,
        ];
    }

    /**
     * Opciones de los selects, tomadas de todo el backlog (sin filtrar) para
     * que elegir una no haga desaparecer las demás.
     *
     * @param  Collection<int, SdpTicket>  $tickets
     * @return array<string, array<string, string>>
     */
    private function opciones(Collection $tickets): array
    {
        $valores = $tickets->map(fn (SdpTicket $t) => $this->valoresDeFiltro($t));

        $opciones = fn (string $filtro, string $sinDato) => $valores->pluck($filtro)->unique()
            ->sortBy(fn (string $v) => [$v === self::SIN_DATO, mb_strtolower($v)])
            ->mapWithKeys(fn (string $v) => [$v => $v === self::SIN_DATO ? $sinDato : $v])
            ->all();

        return [
            'grupo' => $opciones('grupo', 'Sin grupo analítico'),
            'anio' => $valores->pluck('anio')->unique()->sortDesc()->mapWithKeys(fn ($v) => [$v => $v])->all(),
            'departamento' => $opciones('departamento', 'Sin departamento'),
            'tecnico' => $opciones('tecnico', 'Sin asignar'),
            'categoria' => $opciones('categoria', 'Sin categoría'),
        ];
    }

    /**
     * @param  Collection<int, SdpTicket>  $tickets
     * @return Collection<int, SdpTicket>
     */
    private function filtrar(Collection $tickets): Collection
    {
        $activos = array_filter(
            ['grupo' => $this->grupo, 'anio' => $this->anio, 'departamento' => $this->departamento, 'tecnico' => $this->tecnico, 'categoria' => $this->categoria],
            fn (string $v) => $v !== ''
        );

        return $tickets
            ->filter(fn (SdpTicket $t) => array_intersect_assoc($activos, $this->valoresDeFiltro($t)) === $activos)
            ->values();
    }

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

    /** El detalle completo (todas las páginas) con los filtros activos. */
    public function exportarExcel(): StreamedResponse
    {
        $corte = $this->corte();
        $tickets = $this->filtrar($this->pendientesHasta($corte));

        $spreadsheet = new Spreadsheet();
        $hoja = $spreadsheet->getActiveSheet()->setTitle('Detalle');

        $this->writeRow($hoja, 1, ['Folio', 'Asunto', 'Técnico', 'Grupo analítico', 'Departamento', 'Categoría', 'Estado', 'Creado', 'Días']);
        $hoja->getStyle('A1:I1')->getFont()->setBold(true);

        foreach ($tickets as $indice => $ticket) {
            $this->writeRow($hoja, $indice + 2, [
                $ticket->display_id,
                $ticket->asunto,
                $ticket->technician?->nombre ?? 'Sin asignar',
                $this->grupoAnaliticoDe($ticket),
                $ticket->departamento ?: 'Sin departamento',
                $ticket->categoria ?: 'Sin categoría',
                $ticket->estado_nombre,
                $ticket->created_time->copy()->setTimezone(SdpReport::ZONA_HORARIA)->format('d/m/Y'),
                $this->diasDeAntiguedad($ticket, $corte),
            ]);
        }

        foreach (range('A', 'I') as $columna) {
            $hoja->getColumnDimension($columna)->setWidth($columna === 'B' ? 70 : 22);
        }

        return response()->streamDownload(
            fn () => (new XlsxWriter($spreadsheet))->save('php://output'),
            "backlog-{$corte->toDateString()}.xlsx",
            ['Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'],
        );
    }

    /** Fin de ayer, hora de México. */
    private function corte(): Carbon
    {
        return now(SdpReport::ZONA_HORARIA)->subDay()->endOfDay();
    }

    /** @return Collection<int, SdpTicket> del más antiguo al más reciente */
    private function pendientesHasta(Carbon $corte): Collection
    {
        return $this->pendientes($corte->copy()->utc())
            ->select(['id', 'display_id', 'asunto', 'estado_nombre', 'sdp_technician_id', 'categoria', 'departamento', 'created_time'])
            ->with(['technician:id,nombre,grupo_analitico_id', 'technician.grupoAnalitico:id,nombre'])
            ->orderBy('created_time')
            ->get();
    }

    private function diasDeAntiguedad(SdpTicket $ticket, Carbon $corte): int
    {
        return (int) round(
            $ticket->created_time->copy()->setTimezone(SdpReport::ZONA_HORARIA)->startOfDay()
                ->diffInDays($corte->copy()->startOfDay())
        );
    }

    public function render()
    {
        $corte = $this->corte();

        $pendientes = $this->pendientesHasta($corte);

        $tickets = $this->filtrar($pendientes);

        $antiguedad = fn (SdpTicket $t) => $this->diasDeAntiguedad($t, $corte);
        $dias = $tickets->map($antiguedad);

        $pagina = $this->getPage();
        $detalle = new LengthAwarePaginator(
            $tickets->forPage($pagina, self::POR_PAGINA)->values(),
            $tickets->count(),
            self::POR_PAGINA,
            $pagina,
        );

        $grupos = $tickets->countBy(fn (SdpTicket $t) => $this->grupoAnaliticoDe($t))->sortDesc()->all();
        $tecnicos = $this->ranking($tickets, fn (SdpTicket $t) => $t->technician?->nombre, self::TOP);
        $temas = $this->ranking($tickets, fn (SdpTicket $t) => $t->categoria, self::TOP);
        $departamentos = $this->ranking($tickets, fn (SdpTicket $t) => $t->departamento, self::TOP_DEPARTAMENTOS);

        return view('mesaservicio::livewire.dashboards.backlog', [
            'corte' => $corte,
            'opciones' => $this->opciones($pendientes),
            'detalle' => $detalle,
            'antiguedad' => $antiguedad,
            'grupoDe' => fn (SdpTicket $t) => $this->grupoAnaliticoDe($t),
            'hayFiltros' => $this->grupo.$this->anio.$this->departamento.$this->tecnico.$this->categoria !== '',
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
