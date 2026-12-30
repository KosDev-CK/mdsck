<div>
    @push('page-title')
        Validación de activos
    @endpush

    @push('page-actions')
        <x-ui.help-button />
    @endpush

    <x-ui.toast-group>
        @if (session('status'))
            <x-ui.toast variant="success">{{ session('status') }}</x-ui.toast>
        @endif

        @if (session('error'))
            <x-ui.toast variant="error">{{ session('error') }}</x-ui.toast>
        @endif
    </x-ui.toast-group>

    @unless ($puedeValidar)
        <x-ui.alert variant="warning" class="mb-4">
            Tu usuario no está dado de alta como validador, así que puedes consultar esta pantalla pero no validar ni cambiar activos.
            Pide que te den de alta en Catálogos de Inventario → Validador, en el campo "Usuario del sistema".
        </x-ui.alert>
    @endunless

    @php
        $faltas = \Modules\GestionTI\Livewire\Inventarios\ValidacionActivos::FALTAS;
        $estados = \Modules\GestionTI\Livewire\Inventarios\ValidacionActivos::ESTADOS;
        $pageIds = $records->pluck('id')->all();
        $selectedInts = array_map('intval', $selected);
        $todosMarcados = $pageIds !== [] && count(array_diff($pageIds, $selectedInts)) === 0;
        $porcentaje = $resumen['total'] > 0 ? round($resumen['validados'] * 100 / $resumen['total']) : 0;
    @endphp

    <div class="grid grid-cols-1 sm:grid-cols-3 gap-4 mb-4">
        <x-ui.stat-tile label="Activos de cómputo" :value="$resumen['total']" icon="computer-desktop" hint="Laptops y PCs (sin monitores)" />
        <x-ui.stat-tile label="Con datos pendientes" :value="$resumen['pendientes']" icon="exclamation-triangle" color="warning" hint="Les falta al menos un dato de la ficha técnica" />
        <x-ui.stat-tile label="Validados físicamente" :value="$resumen['validados']" icon="check-badge" color="success" :hint="$porcentaje.'% del total'" />
    </div>

    <x-ui.card padding="p-5">
        <div class="flex flex-wrap gap-2 mb-4">
            <span class="text-xs text-gray-500 dark:text-gray-400 self-center">Faltan:</span>
            @foreach ($faltas as $columna => $etiqueta)
                <button
                    type="button"
                    wire:click="$set('faltaFilter', '{{ $faltaFilter === $columna ? '' : $columna }}')"
                    @class([
                        'px-2.5 py-1 text-xs font-medium rounded-full transition',
                        'bg-primary text-white' => $faltaFilter === $columna,
                        'bg-danger/10 text-danger hover:brightness-95' => $faltaFilter !== $columna,
                    ])
                >
                    {{ $etiqueta }} ({{ $resumen['faltas'][$columna] }})
                </button>
            @endforeach
        </div>

        <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-3 xl:grid-cols-5 gap-3 mb-4">
            <input
                wire:model.live.debounce.300ms="search"
                type="search"
                placeholder="Código, serie, hostname o empleado..."
                class="w-full rounded-md border-gray-300 shadow-sm sm:text-sm dark:bg-gray-800 dark:border-gray-700 dark:text-gray-100"
            >

            <x-ui.select name="estadoFilter" wire:model.live="estadoFilter">
                @foreach ($estados as $valor => $etiqueta)
                    <option value="{{ $valor }}">{{ $etiqueta }}</option>
                @endforeach
            </x-ui.select>

            <x-ui.select name="tipoEquipoFilter" wire:model.live="tipoEquipoFilter">
                <option value="">Todos los tipos</option>
                @foreach ($tipoEquipoOptions as $tipo)
                    <option value="{{ $tipo->id }}">{{ $tipo->nombre_conocido ?? $tipo->nombre }}</option>
                @endforeach
            </x-ui.select>

            <x-ui.select name="ubicacionFilter" wire:model.live="ubicacionFilter">
                <option value="">Todas las ubicaciones</option>
                @foreach ($ubicacionOptions as $ubicacion)
                    <option value="{{ $ubicacion->id }}">{{ $ubicacion->nombre_conocido ?? $ubicacion->nombre }}</option>
                @endforeach
            </x-ui.select>

            <x-ui.select name="empresaFilter" wire:model.live="empresaFilter">
                <option value="">Todas las empresas</option>
                @foreach ($empresaOptions as $empresa)
                    <option value="{{ $empresa->id }}">{{ $empresa->nombre_comercial }}</option>
                @endforeach
            </x-ui.select>
        </div>

        @if (count($selectedInts) > 0)
            <div class="mb-4 flex flex-wrap items-end gap-3 rounded-lg border border-primary/30 bg-primary/5 p-3">
                <p class="text-sm text-gray-700 dark:text-gray-200">
                    <strong>{{ count($selectedInts) }}</strong> activo(s) marcado(s)
                </p>
                <div class="min-w-[12rem]">
                    <x-ui.select label="Asignar tipo de disco" name="bulkTipoDiscoId" wire:model="bulkTipoDiscoId">
                        <option value="">Selecciona...</option>
                        @foreach ($tipoDiscoOptions as $tipoDisco)
                            <option value="{{ $tipoDisco->id }}">{{ $tipoDisco->nombre }}</option>
                        @endforeach
                    </x-ui.select>
                </div>
                <x-ui.button type="button" wire:click="aplicarTipoDiscoLote" wire:confirm="¿Asignar este tipo de disco a los {{ count($selectedInts) }} activos marcados? Los ya validados físicamente se omiten.">
                    Asignar a los marcados
                </x-ui.button>
                <x-ui.button type="button" variant="secondary" wire:click="clearSelection">Limpiar selección</x-ui.button>
                @error('bulkTipoDiscoId') <p class="w-full text-xs text-danger">{{ $message }}</p> @enderror
                @error('selected') <p class="w-full text-xs text-danger">{{ $message }}</p> @enderror
            </div>
        @endif

        <x-ui.table
            :headers="[['label' => '', 'class' => 'w-8'], 'Equipo', 'Empleado', 'Procesador', 'RAM', 'Almacenamiento', 'Tipo de disco', 'SO', 'Validación', '']"
            :empty="$records->isEmpty()"
            empty-description="Ningún activo coincide con los filtros."
        >
            @foreach ($records as $asset)
                @php
                    $empleado = $asset->assignments->first()?->empleado;
                    $celda = fn ($valor) => $valor ?: null;
                @endphp
                <tr wire:key="validacion-{{ $asset->id }}" class="border-b border-gray-50 hover:bg-gray-50 dark:border-gray-800 dark:hover:bg-gray-800/50 transition-colors align-top">
                    <td class="py-2">
                        <input
                            type="checkbox"
                            value="{{ $asset->id }}"
                            wire:model.live="selected"
                            class="rounded border-gray-300 text-primary focus:ring-primary dark:bg-gray-800 dark:border-gray-700"
                        >
                    </td>
                    <td class="py-2">
                        <span class="font-medium text-gray-900 dark:text-gray-100">{{ $asset->codigo }}</span>
                        <a href="{{ route('gestionti.ficha-activo.show', $asset->id) }}" class="ml-1 text-xs text-primary hover:brightness-90">Ver ficha</a>
                        <span class="block text-xs text-gray-500 dark:text-gray-400">
                            {{ trim(($asset->marca?->nombre ?? '').' '.($asset->modelo?->nombre ?? '')) ?: ($asset->tipoEquipo?->nombre ?? '—') }}
                            · {{ $asset->numero_serie ?? 'sin serie' }}
                        </span>
                        @if (! empty($asset->especificaciones['hostname']))
                            <span class="block text-xs text-gray-400">{{ $asset->especificaciones['hostname'] }}</span>
                        @endif
                    </td>
                    <td class="py-2 text-gray-600 dark:text-gray-300">
                        @if ($empleado)
                            {{ $empleado->nombre }}
                            <span class="block text-xs text-gray-400">{{ $empleado->numero_empleado }}</span>
                        @else
                            <span class="text-gray-400">—</span>
                        @endif
                    </td>
                    @foreach ([$asset->procesador?->nombre, $asset->ram?->nombre, $asset->almacenamiento?->nombre, $asset->tipoDisco?->nombre, $asset->sistemaOperativo?->nombre] as $valor)
                        <td class="py-2">
                            @if ($valor)
                                <span class="text-gray-700 dark:text-gray-200">{{ $valor }}</span>
                            @else
                                <x-ui.badge color="red">Falta</x-ui.badge>
                            @endif
                        </td>
                    @endforeach
                    <td class="py-2 whitespace-nowrap">
                        @if ($asset->validacion_fisica_at)
                            <x-ui.badge color="emerald">Validado</x-ui.badge>
                            <span class="block text-xs text-gray-400">
                                {{ $asset->validacion_fisica_at->enHoraLocal()->format('d/m/Y') }}@if ($asset->validadoFisicamentePor) · {{ $asset->validadoFisicamentePor->name }}@endif
                            </span>
                        @else
                            <x-ui.badge color="gray">Sin validar</x-ui.badge>
                        @endif
                        @if ($asset->compliance?->fecha_validacion)
                            <span class="block text-xs text-gray-400" title="Fecha de Validación / Validado por (último en actualizar el activo)">
                                Últ. actualización: {{ \Illuminate\Support\Carbon::parse($asset->compliance->fecha_validacion)->format('d/m/Y') }}@if ($asset->compliance->validadoPor) · {{ $asset->compliance->validadoPor->nombre }}@endif
                            </span>
                        @endif
                    </td>
                    <td class="py-2 text-right whitespace-nowrap">
                        <x-ui.row-actions>
                            <x-ui.icon-button wire:click="openEdit({{ $asset->id }})" icon="heroicon-o-pencil-square" title="Capturar / validar ficha técnica" />
                            @if ($asset->procesador_id && $asset->ram_id && $asset->almacenamiento_id && $asset->tipo_disco_id && $asset->sistema_operativo_id)
                                <x-ui.icon-button
                                    wire:click="validarRapido({{ $asset->id }})"
                                    wire:confirm="¿Confirmas que revisaste físicamente {{ $asset->codigo }} y que sus datos son correctos? Se registra tu validación en la bitácora."
                                    icon="heroicon-o-check-circle"
                                    title="Validar sin cambios (los datos ya son correctos)"
                                />
                            @else
                                {{-- Siempre visible para que se encuentre; sin los 5 datos no se puede validar "sin cambios". --}}
                                <x-ui.icon-button
                                    disabled
                                    icon="heroicon-o-check-circle"
                                    title="Para validar sin cambios primero completa los datos que faltan (lápiz)"
                                />
                            @endif
                            <x-ui.icon-button wire:click="verHistorial({{ $asset->id }})" icon="heroicon-o-clock" title="Historial de cambios y validaciones" />
                            @if ($asset->validacion_fisica_at && $puedeQuitar)
                                <x-ui.icon-button wire:click="quitarValidacion({{ $asset->id }})" wire:confirm="¿Quitar la validación física de {{ $asset->codigo }}? La importación del Excel volverá a poder actualizar su ficha técnica." icon="heroicon-o-arrow-uturn-left" title="Quitar validación" />
                            @endif
                        </x-ui.row-actions>
                    </td>
                </tr>
            @endforeach
        </x-ui.table>

        @if ($records->isNotEmpty())
            <div class="mt-3 flex items-center gap-2 text-xs text-gray-500 dark:text-gray-400">
                <button type="button" wire:click="toggleSelectPage(@js($pageIds))" class="text-primary hover:brightness-90">
                    {{ $todosMarcados ? 'Desmarcar los de esta página' : 'Marcar todos los de esta página' }}
                </button>
            </div>
        @endif

        <div class="mt-4">{{ $records->links() }}</div>
    </x-ui.card>

    <x-ui.modal model="showModal" title="Capturar / validar ficha técnica" max-width="max-w-2xl">
        <form wire:submit="save" class="space-y-4">
            <p class="text-xs text-gray-500 dark:text-gray-400">
                Captura lo que ves en el equipo. Si falta un valor en la lista, agrégalo antes en Catálogos de Inventario.
            </p>

            <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
                <x-ui.select label="Procesador" name="form.procesador_id" wire:model="form.procesador_id">
                    <option value="">Sin dato</option>
                    @foreach ($procesadorOptions as $opcion)
                        <option value="{{ $opcion->id }}">{{ $opcion->nombre }}</option>
                    @endforeach
                </x-ui.select>

                <x-ui.select label="RAM" name="form.ram_id" wire:model="form.ram_id">
                    <option value="">Sin dato</option>
                    @foreach ($ramOptions as $opcion)
                        <option value="{{ $opcion->id }}">{{ $opcion->nombre }}</option>
                    @endforeach
                </x-ui.select>

                <x-ui.select label="Almacenamiento (capacidad)" name="form.almacenamiento_id" wire:model="form.almacenamiento_id">
                    <option value="">Sin dato</option>
                    @foreach ($almacenamientoOptions as $opcion)
                        <option value="{{ $opcion->id }}">{{ $opcion->nombre }}</option>
                    @endforeach
                </x-ui.select>

                <x-ui.select label="Tipo de disco" name="form.tipo_disco_id" wire:model="form.tipo_disco_id">
                    <option value="">Sin dato</option>
                    @foreach ($tipoDiscoOptions as $opcion)
                        <option value="{{ $opcion->id }}">{{ $opcion->nombre }}</option>
                    @endforeach
                </x-ui.select>

                <x-ui.select label="Sistema operativo" name="form.sistema_operativo_id" wire:model="form.sistema_operativo_id">
                    <option value="">Sin dato</option>
                    @foreach ($sistemaOperativoOptions as $opcion)
                        <option value="{{ $opcion->id }}">{{ $opcion->nombre }}</option>
                    @endforeach
                </x-ui.select>
            </div>

            @foreach (['form.procesador_id', 'form.ram_id', 'form.almacenamiento_id', 'form.tipo_disco_id', 'form.sistema_operativo_id'] as $campo)
                @error($campo) <p class="text-xs text-danger">{{ $message }}</p> @enderror
            @endforeach

            <label class="flex items-start gap-2 text-sm text-gray-700 dark:text-gray-200">
                <input type="checkbox" wire:model="form.marcar_validado" class="mt-0.5 rounded border-gray-300 text-primary focus:ring-primary dark:bg-gray-800 dark:border-gray-700">
                <span>
                    Marcar como validado físicamente
                    <span class="block text-xs text-gray-500 dark:text-gray-400">Evita que la importación del Excel pise estos datos. De cualquier forma, al guardar queda registrado en la bitácora quién cambió qué y cuándo, y se actualizan "Fecha de Validación" y "Validado por" con tu usuario.</span>
                </span>
            </label>

            <div class="flex justify-end gap-2">
                <x-ui.button type="button" variant="secondary" wire:click="cancelEdit">Cancelar</x-ui.button>
                <x-ui.button type="submit">Guardar</x-ui.button>
            </div>
        </form>
    </x-ui.modal>

    <x-ui.modal model="showHistorial" title="Historial — {{ $historialAsset?->codigo }}" max-width="max-w-3xl">
        @php
            $accionColor = [
                'validacion' => 'emerald',
                'captura' => 'info',
                'lote' => 'amber',
                'quitar_validacion' => 'gray',
            ];
        @endphp

        @if ($historial->isEmpty())
            <x-ui.empty-state description="Este activo todavía no tiene validaciones ni cambios registrados desde esta pantalla." />
        @else
            <ul class="space-y-4">
                @foreach ($historial as $registro)
                    <li wire:key="historial-{{ $registro->id }}" class="border-b border-gray-100 pb-3 last:border-0 dark:border-gray-800">
                        <div class="flex flex-wrap items-center justify-between gap-2">
                            <div class="flex items-center gap-2">
                                <x-ui.badge :color="$accionColor[$registro->accion] ?? 'gray'">{{ \Modules\GestionTI\Support\Validacion\RegistradorValidacion::ACCIONES[$registro->accion] ?? $registro->accion }}</x-ui.badge>
                                <span class="text-sm text-gray-900 dark:text-gray-100">{{ $registro->usuario_nombre ?? 'Usuario eliminado' }}</span>
                                @if ($registro->validador_id)
                                    <span class="text-xs text-gray-400">(validador #{{ $registro->validador_id }})</span>
                                @endif
                            </div>
                            <span class="text-xs text-gray-500 dark:text-gray-400 whitespace-nowrap">{{ $registro->created_at->enHoraLocal()->format('d/m/Y H:i') }}</span>
                        </div>
                        @if (! empty($registro->cambios))
                            <ul class="mt-2 space-y-0.5 text-sm text-gray-600 dark:text-gray-300">
                                @foreach ($registro->cambios as $cambio)
                                    <li>
                                        <span class="font-medium">{{ $cambio['campo'] }}:</span>
                                        <span class="text-gray-400">{{ $cambio['antes'] ?? 'sin dato' }}</span>
                                        &rarr;
                                        <span>{{ $cambio['despues'] ?? 'sin dato' }}</span>
                                    </li>
                                @endforeach
                            </ul>
                        @else
                            <p class="mt-1 text-sm text-gray-400">Sin cambios en los datos.</p>
                        @endif
                    </li>
                @endforeach
            </ul>
        @endif

        <div class="mt-4 flex justify-end">
            <x-ui.button type="button" variant="secondary" wire:click="cerrarHistorial">Cerrar</x-ui.button>
        </div>
    </x-ui.modal>

    <x-ui.help-modal titulo="Validación de activos" :pdf-url="route('gestionti.ayuda.pdf', 'validacion-activos')">
        @include('gestionti::ayuda.contenido', ['contenido' => \Modules\GestionTI\Support\Ayuda\AyudaCatalog::contenido('validacion-activos')])
    </x-ui.help-modal>
</div>
