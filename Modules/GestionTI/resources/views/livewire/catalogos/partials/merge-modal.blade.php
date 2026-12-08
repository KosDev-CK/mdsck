{{--
    Modal "Fusionar duplicados" compartido por Catálogos de Núcleo / Compras / Inventario
    (lógica en App\Concerns\MergesCatalogDuplicates). Se marcan VARIOS registros a
    eliminar (casilla) y UNO solo que se conserva (botón de opción). Espera en el
    ámbito: $config, $mergeOptions, $mergeDeleteIds, $mergeKeepId.
--}}
@php
    $mergeIds = collect($mergeDeleteIds)->map(fn ($id) => (int) $id);
    $mergeDeleteLabels = $mergeOptions->whereIn('id', $mergeIds->all())->map(fn ($o) => $this->mergeOptionLabel($o))->values();
    $mergeKeepLabel = $mergeKeepId ? $this->mergeOptionLabel($mergeOptions->firstWhere('id', $mergeKeepId)) : '(sin seleccionar)';
    $mergeConfirmMessage = $mergeDeleteLabels->isEmpty()
        ? '¿Fusionar duplicados?'
        : '¿Fusionar duplicados? Se eliminarán permanentemente '.$mergeDeleteLabels->count().' registro(s) ("'.$mergeDeleteLabels->implode('", "').'") y todas sus referencias se repuntarán hacia "'.$mergeKeepLabel.'". Esta acción no se puede deshacer.';
@endphp

<x-ui.modal model="showMergeModal" title="Fusionar duplicados — {{ $config['label'] }}" max-width="max-w-2xl">
    <form wire:submit="confirmMerge" class="space-y-4" x-data="{ q: '' }">
        <p class="text-xs text-gray-500 dark:text-gray-400">
            Marca <strong>todos los duplicados</strong> que quieres eliminar y elige <strong>uno solo para conservar</strong>.
            Todo lo que usaba los duplicados pasa al registro que conservas.
        </p>

        <div class="flex flex-wrap items-center gap-2">
            <div class="min-w-[12rem] flex-1">
                <x-ui.input type="search" placeholder="Filtrar la lista…" x-model="q" class="h-9" />
            </div>
            <x-ui.button type="button" variant="secondary"
                x-on:click="$wire.selectAllVisibleForMerge([...$refs.lista.querySelectorAll('[data-merge-row]:not([hidden])')].map(r => r.dataset.mergeRow))">
                Marcar los visibles
            </x-ui.button>
            <x-ui.button type="button" variant="secondary" wire:click="clearMergeSelection">Desmarcar todos</x-ui.button>
        </div>

        <div class="rounded-lg border border-gray-200 dark:border-gray-700">
            <div class="grid grid-cols-[auto_1fr_auto] gap-x-3 border-b border-gray-200 bg-gray-50 px-3 py-2 text-xs font-medium text-gray-500 dark:border-gray-700 dark:bg-gray-800 dark:text-gray-400">
                <span>Eliminar</span>
                <span>Registro</span>
                <span>Conservar</span>
            </div>

            <div x-ref="lista" class="max-h-80 overflow-y-auto divide-y divide-gray-100 dark:divide-gray-800">
                @foreach ($mergeOptions as $option)
                    @php
                        $mergeLabel = $this->mergeOptionLabel($option);
                        $esConservado = (int) $mergeKeepId === $option->id;
                    @endphp
                    <label
                        wire:key="merge-row-{{ $option->id }}"
                        data-merge-row="{{ $option->id }}"
                        data-label="{{ mb_strtolower($mergeLabel) }}"
                        x-show="q === '' || $el.dataset.label.includes(q.toLowerCase())"
                        class="grid cursor-pointer grid-cols-[auto_1fr_auto] items-center gap-x-3 px-3 py-1.5 text-sm hover:bg-gray-50 dark:hover:bg-gray-800/50 {{ $esConservado ? 'bg-success/10' : '' }}"
                    >
                        <input type="checkbox" value="{{ $option->id }}" wire:model.live="mergeDeleteIds" @disabled($esConservado)
                            class="rounded border-gray-300 text-danger focus:ring-danger dark:bg-gray-800 dark:border-gray-700">
                        <span class="truncate text-gray-900 dark:text-gray-100">{{ $mergeLabel }}</span>
                        <input type="radio" name="mergeKeepId" value="{{ $option->id }}" wire:model.live="mergeKeepId"
                            class="border-gray-300 text-success focus:ring-success dark:bg-gray-800 dark:border-gray-700">
                    </label>
                @endforeach
            </div>
        </div>

        @error('mergeDeleteIds') <p class="text-xs text-danger">{{ $message }}</p> @enderror
        @error('mergeDeleteIds.*') <p class="text-xs text-danger">{{ $message }}</p> @enderror
        @error('mergeKeepId') <p class="text-xs text-danger">{{ $message }}</p> @enderror

        <p class="text-xs text-gray-600 dark:text-gray-300">
            <strong>{{ $mergeDeleteLabels->count() }}</strong> a eliminar →
            se conserva: <strong>{{ $mergeKeepLabel }}</strong>
        </p>

        <x-ui.alert variant="warning">
            Esta acción elimina permanentemente los registros marcados y repunta todas sus referencias hacia el registro que se conserva. No se puede deshacer.
        </x-ui.alert>

        <div class="flex justify-end gap-2">
            <x-ui.button type="button" variant="secondary" wire:click="cancelMerge">Cancelar</x-ui.button>
            <x-ui.button type="submit" variant="danger" wire:confirm="{{ $mergeConfirmMessage }}">
                Fusionar
            </x-ui.button>
        </div>
    </form>
</x-ui.modal>
