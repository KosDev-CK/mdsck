<div class="space-y-6">
    <p class="text-sm text-gray-500 dark:text-gray-400">
        Pendientes creados hasta el <span class="font-medium text-gray-700 dark:text-gray-300">{{ $corte->translatedFormat('j \d\e F \d\e Y') }}</span>, con su estado actual.
    </p>

    @if ($total === 0)
        <x-ui.card padding="p-5">
            <x-ui.empty-state title="Sin backlog" description="No hay tickets pendientes creados hasta ayer." />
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
                            async init() { this.chart = await window.initChart(this.$el, @js($grafica['option'])); },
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
    @endif
</div>
