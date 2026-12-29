<div class="space-y-6">
    <p class="text-sm text-gray-500 dark:text-gray-400">
        Pendientes creados hasta el <span class="font-medium text-gray-700 dark:text-gray-300">{{ $corte->translatedFormat('j \d\e F \d\e Y') }}</span>, con su estado actual.
    </p>

    <x-ui.card padding="p-5">
        <div class="grid grid-cols-1 gap-4 sm:grid-cols-2 lg:grid-cols-5">
            @foreach (['grupo' => ['Grupo analítico', 'Todos'], 'anio' => ['Año de creación', 'Todos'], 'departamento' => ['Departamento', 'Todos'], 'tecnico' => ['Técnico', 'Todos'], 'categoria' => ['Categoría', 'Todas']] as $filtro => [$etiqueta, $todos])
                <x-ui.select :label="$etiqueta" :name="$filtro" wire:model.live="{{ $filtro }}" wire:key="filtro-{{ $filtro }}">
                    <option value="">{{ $todos }}</option>
                    @foreach ($opciones[$filtro] as $valor => $texto)
                        <option value="{{ $valor }}">{{ $texto }}</option>
                    @endforeach
                </x-ui.select>
            @endforeach
        </div>

        <p class="mt-3 text-xs text-gray-500 dark:text-gray-400">
            Haz clic en una barra de las gráficas para filtrar; otro clic en la misma la quita.
        </p>

        @if ($hayFiltros)
            <button type="button" wire:click="limpiarFiltros" class="mt-3 text-xs font-medium text-gray-500 hover:text-gray-700 dark:text-gray-400 dark:hover:text-gray-200">
                Limpiar filtros
            </button>
        @endif
    </x-ui.card>

    @if ($total === 0)
        <x-ui.card padding="p-5">
            <x-ui.empty-state title="Sin backlog" :description="$hayFiltros ? 'Ningún ticket pendiente coincide con los filtros.' : 'No hay tickets pendientes creados hasta ayer.'" />
        </x-ui.card>
    @else
        <div class="grid grid-cols-1 gap-4 sm:grid-cols-2 lg:grid-cols-4">
            <x-ui.stat-tile variant="accent" label="Tickets en backlog" :value="number_format($total)" color="primary" />
            <x-ui.stat-tile variant="accent" label="Antigüedad promedio" :value="number_format($promedio, 1).' días'" color="warning" hint="De la creación a ayer" />
            <x-ui.stat-tile variant="accent" label="Antigüedad mínima" :value="number_format($minimo).($minimo === 1 ? ' día' : ' días')" color="success" hint="Ticket pendiente más reciente" />
            <x-ui.stat-tile variant="accent" label="Antigüedad máxima" :value="number_format($maximo).($maximo === 1 ? ' día' : ' días')" color="danger" hint="Ticket pendiente más antiguo" />
        </div>

        <div class="grid grid-cols-1 gap-6 lg:grid-cols-2">
            @foreach ($graficas as $clave => $grafica)
                <x-ui.card padding="p-5" wire:key="backlog-card-{{ $clave }}">
                    <h2 class="mb-3 text-sm font-semibold text-gray-900 dark:text-gray-100">{{ $grafica['titulo'] }}</h2>

                    <div
                        wire:key="backlog-chart-{{ $clave }}-{{ md5(json_encode($grafica['option'])) }}"
                        wire:ignore
                        x-data="{
                            chart: null,
                            async init() {
                                this.chart = await window.initChart(this.$el, @js($grafica['option']));
                                this.chart.onClick((params) => $wire.filtrarPorGrafica('{{ $clave }}', params.name));
                            },
                            destroy() { this.chart?.dispose(); },
                        }"
                        style="height: {{ $grafica['alto'] }}px"
                    ></div>

                    @if ($grafica['nota'])
                        <p class="mt-2 text-xs text-gray-500 dark:text-gray-400">{{ $grafica['nota'] }}</p>
                    @endif
                </x-ui.card>
            @endforeach
        </div>

        <x-ui.card padding="p-5">
            <div class="mb-3 flex flex-wrap items-center justify-between gap-3">
                <h2 class="text-sm font-semibold text-gray-900 dark:text-gray-100">Detalle de tickets</h2>

                <x-ui.button variant="secondary" size="sm" wire:click="exportarExcel" wire:loading.attr="disabled" wire:target="exportarExcel">
                    Descargar Excel
                </x-ui.button>
            </div>

            <x-ui.table :headers="['Folio', 'Asunto', 'Técnico', 'Grupo analítico', 'Departamento', 'Categoría', 'Estado', 'Creado', 'Días']">
                @foreach ($detalle as $ticket)
                    <tr wire:key="detalle-{{ $ticket->id }}" class="border-b border-gray-50 align-top text-gray-500 dark:border-gray-800 dark:text-gray-400">
                        <td class="py-2 pr-3 font-medium text-gray-900 dark:text-gray-100">{{ $ticket->display_id }}</td>
                        <td class="min-w-64 py-2 pr-3 text-gray-700 dark:text-gray-300">{{ $ticket->asunto }}</td>
                        <td class="py-2 pr-3">{{ $ticket->technician?->nombre ?? 'Sin asignar' }}</td>
                        <td class="py-2 pr-3">{{ $grupoDe($ticket) }}</td>
                        <td class="py-2 pr-3">{{ $ticket->departamento ?: 'Sin departamento' }}</td>
                        <td class="py-2 pr-3">{{ $ticket->categoria ?: 'Sin categoría' }}</td>
                        <td class="py-2 pr-3">{{ $ticket->estado_nombre }}</td>
                        <td class="whitespace-nowrap py-2 pr-3">{{ $ticket->created_time->copy()->setTimezone(\Modules\MesaServicio\Models\SdpReport::ZONA_HORARIA)->format('d/m/Y') }}</td>
                        <td class="py-2 text-right font-semibold text-gray-900 dark:text-gray-100">{{ number_format($antiguedad($ticket)) }}</td>
                    </tr>
                @endforeach
            </x-ui.table>

            <div class="mt-4">{{ $detalle->links() }}</div>
        </x-ui.card>
    @endif
</div>
