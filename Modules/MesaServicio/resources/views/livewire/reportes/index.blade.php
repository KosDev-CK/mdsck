<div>
    @push('page-title')
        Reportes
    @endpush

    @push('page-actions')
        <x-ui.help-button />
    @endpush

    <x-ui.card padding="p-5">
        <div class="flex flex-wrap gap-1 border-b border-gray-100 dark:border-gray-800 mb-4">
            @foreach ($pestanas as $tipo => $pestana)
                <button
                    type="button"
                    wire:click="setTab('{{ $tipo }}')"
                    wire:key="tab-{{ $tipo }}"
                    class="px-3 py-2 text-sm font-medium border-b-2 -mb-px transition-colors
                        {{ $tabActiva === $tipo
                            ? 'border-primary text-primary'
                            : 'border-transparent text-gray-500 hover:text-gray-700 dark:text-gray-400 dark:hover:text-gray-200' }}"
                >
                    {{ $pestana['etiqueta'] }}
                </button>
            @endforeach
        </div>

        <div class="mb-4">
            <h2 class="text-sm font-semibold text-gray-900 dark:text-gray-100">Historial de cierres</h2>
            <p class="text-xs text-gray-500 dark:text-gray-400">{{ $pestanas[$tabActiva]['descripcion'] }}</p>
        </div>

        <x-ui.table
            :headers="['Periodo', 'Tipo', 'Total de tickets', 'Generado el', '']"
            :empty="$reports->isEmpty()"
            empty-title="Sin cierres generados todavía"
            :empty-description="$pestanas[$tabActiva]['vacio']"
        >
            @foreach ($reports as $report)
                <tr wire:key="reporte-{{ $report->id }}" class="border-b border-gray-50 dark:border-gray-800">
                    <td class="py-2 font-medium text-gray-900 dark:text-gray-100">{{ $report->periodoLegible() }}</td>
                    <td class="py-2">
                        <x-ui.badge color="indigo">{{ ucfirst($report->tipo) }}</x-ui.badge>
                    </td>
                    <td class="py-2 text-gray-500 dark:text-gray-400">{{ $report->resumen_metricas['total'] ?? 0 }}</td>
                    <td class="py-2 text-gray-500 dark:text-gray-400">{{ $report->generado_en->format('d/m/Y H:i') }}</td>
                    <td class="py-2 text-right">
                        <x-ui.button wire:click="download({{ $report->id }})" variant="secondary" size="sm">
                            Descargar
                        </x-ui.button>
                    </td>
                </tr>
            @endforeach
        </x-ui.table>
    </x-ui.card>

    <x-ui.help-modal titulo="Reportes" :pdf-url="route('mesaservicio.ayuda.pdf', 'reportes')">
        @include('mesaservicio::ayuda.contenido', ['contenido' => \Modules\MesaServicio\Support\Ayuda\AyudaCatalog::contenido('reportes')])
    </x-ui.help-modal>
</div>
