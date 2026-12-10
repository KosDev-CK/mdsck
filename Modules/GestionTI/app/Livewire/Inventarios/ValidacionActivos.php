<?php

namespace Modules\GestionTI\Livewire\Inventarios;

use Illuminate\Support\Facades\DB;
use Livewire\Attributes\Layout;
use Livewire\Component;
use Livewire\WithPagination;
use Modules\GestionTI\Models\Almacenamiento;
use Modules\GestionTI\Models\Asset;
use Modules\GestionTI\Models\Empresa;
use Modules\GestionTI\Models\Procesador;
use Modules\GestionTI\Models\Ram;
use Modules\GestionTI\Models\SistemaOperativo;
use Modules\GestionTI\Models\TipoDisco;
use Modules\GestionTI\Models\TipoEquipo;
use Modules\GestionTI\Models\Ubicacion;
use Modules\GestionTI\Support\Validacion\RegistradorValidacion;
use Modules\GestionTI\Support\Validacion\SinPermisoParaQuitarValidacionException;
use Modules\GestionTI\Support\Validacion\UsuarioSinValidadorException;

/**
 * Validación física de la ficha técnica de los activos de cómputo: completar o
 * corregir procesador, RAM, almacenamiento, tipo de disco y sistema operativo
 * con lo que se ve en el equipo, y dejar constancia de quién lo revisó y cuándo.
 *
 * Un activo validado ya no recibe esos 5 campos desde la importación del Excel
 * (ver `ImportarHistoricoCommand` / `Asset::CAMPOS_FICHA_TECNICA`).
 * Los monitores quedan fuera: no tienen procesador, RAM, disco ni sistema operativo.
 */
#[Layout('layouts.app')]
class ValidacionActivos extends Component
{
    use WithPagination;

    /** Tipos de equipo que no llevan ficha técnica de cómputo. */
    public const TIPOS_SIN_FICHA = ['Monitor'];

    public const ESTADOS = [
        'pendientes' => 'Con datos pendientes',
        'sin_validar' => 'Sin validar físicamente',
        'validados' => 'Validados físicamente',
        'todos' => 'Todos',
    ];

    public const FALTAS = [
        'procesador_id' => 'Sin procesador',
        'ram_id' => 'Sin RAM',
        'almacenamiento_id' => 'Sin almacenamiento',
        'tipo_disco_id' => 'Sin tipo de disco',
        'sistema_operativo_id' => 'Sin sistema operativo',
    ];

    public string $search = '';

    public string $estadoFilter = 'todos';

    public string $faltaFilter = '';

    public string $tipoEquipoFilter = '';

    public string $ubicacionFilter = '';

    public string $empresaFilter = '';

    /** Ids de activos marcados para la acción por lote. @var array<int, int|string> */
    public array $selected = [];

    public ?int $bulkTipoDiscoId = null;

    // Modal de captura / validación de un activo.
    public bool $showModal = false;

    public ?int $editingId = null;

    public array $form = [];

    // Modal de historial (bitácora) de un activo.
    public bool $showHistorial = false;

    public ?int $historialAssetId = null;

    public function updatingSearch(): void
    {
        $this->resetPage();
    }

    public function updatingEstadoFilter(): void
    {
        $this->resetPage();
    }

    public function updatingFaltaFilter(): void
    {
        $this->resetPage();
    }

    public function updatingTipoEquipoFilter(): void
    {
        $this->resetPage();
    }

    public function updatingUbicacionFilter(): void
    {
        $this->resetPage();
    }

    public function updatingEmpresaFilter(): void
    {
        $this->resetPage();
    }

    /** Activos de cómputo (todo menos monitores). */
    private function computoQuery()
    {
        return Asset::query()->whereHas('tipoEquipo', fn ($q) => $q->whereNotIn('nombre', self::TIPOS_SIN_FICHA));
    }

    private function filteredQuery()
    {
        $query = $this->computoQuery();

        match ($this->estadoFilter) {
            'pendientes' => $query->where(function ($q) {
                foreach (array_keys(self::FALTAS) as $columna) {
                    $q->orWhereNull($columna);
                }
            }),
            'sin_validar' => $query->whereNull('validacion_fisica_at'),
            'validados' => $query->whereNotNull('validacion_fisica_at'),
            default => null,
        };

        if (array_key_exists($this->faltaFilter, self::FALTAS)) {
            $query->whereNull($this->faltaFilter);
        }

        if ($this->tipoEquipoFilter !== '') {
            $query->where('tipo_equipo_id', $this->tipoEquipoFilter);
        }

        if ($this->ubicacionFilter !== '') {
            $query->where('ubicacion_actual_id', $this->ubicacionFilter);
        }

        if ($this->empresaFilter !== '') {
            $query->whereHas('assignments', fn ($q) => $q->whereNull('fecha_devolucion')
                ->whereHas('empleado', fn ($e) => $e->where('empresa_id', $this->empresaFilter)));
        }

        $term = trim($this->search);

        if ($term !== '') {
            $query->where(function ($q) use ($term) {
                $q->where('codigo', 'like', "%{$term}%")
                    ->orWhere('numero_serie', 'like', "%{$term}%")
                    ->orWhere('service_tag', 'like', "%{$term}%")
                    ->orWhere('especificaciones->hostname', 'like', "%{$term}%")
                    ->orWhereHas('assignments', fn ($a) => $a->whereNull('fecha_devolucion')
                        ->whereHas('empleado', fn ($e) => $e->where('nombre', 'like', "%{$term}%")
                            ->orWhere('numero_empleado', 'like', "%{$term}%")));
            });
        }

        return $query;
    }

    /** Totales de la cabecera, sobre todos los activos de cómputo (sin filtros). */
    private function resumen(): array
    {
        $fila = $this->computoQuery()->toBase()->selectRaw(
            'count(*) as total,'
            .'sum(case when validacion_fisica_at is not null then 1 else 0 end) as validados,'
            .'sum(case when procesador_id is null or ram_id is null or almacenamiento_id is null or tipo_disco_id is null or sistema_operativo_id is null then 1 else 0 end) as pendientes,'
            .'sum(case when procesador_id is null then 1 else 0 end) as f_procesador_id,'
            .'sum(case when ram_id is null then 1 else 0 end) as f_ram_id,'
            .'sum(case when almacenamiento_id is null then 1 else 0 end) as f_almacenamiento_id,'
            .'sum(case when tipo_disco_id is null then 1 else 0 end) as f_tipo_disco_id,'
            .'sum(case when sistema_operativo_id is null then 1 else 0 end) as f_sistema_operativo_id'
        )->first();

        return [
            'total' => (int) $fila->total,
            'validados' => (int) $fila->validados,
            'pendientes' => (int) $fila->pendientes,
            'faltas' => collect(array_keys(self::FALTAS))->mapWithKeys(fn ($c) => [$c => (int) $fila->{'f_'.$c}])->all(),
        ];
    }

    // ---------------------------------------------------------------- captura / validación

    /** Solo quien ya está dado de alta (y activo) como Validador puede validar o cambiar activos. */
    private function exigirValidador(): bool
    {
        if (app(RegistradorValidacion::class)->puedeValidar(auth()->user())) {
            return true;
        }

        session()->flash('error', (new UsuarioSinValidadorException())->getMessage());

        return false;
    }

    public function openEdit(int $id): void
    {
        if (! $this->exigirValidador()) {
            return;
        }

        $asset = $this->computoQuery()->findOrFail($id);

        $this->editingId = $asset->id;
        $this->form = [
            'procesador_id' => $asset->procesador_id,
            'ram_id' => $asset->ram_id,
            'almacenamiento_id' => $asset->almacenamiento_id,
            'tipo_disco_id' => $asset->tipo_disco_id,
            'sistema_operativo_id' => $asset->sistema_operativo_id,
            'marcar_validado' => true,
        ];
        $this->resetValidation();
        $this->showModal = true;
    }

    public function cancelEdit(): void
    {
        $this->showModal = false;
        $this->editingId = null;
        $this->form = [];
        $this->resetValidation();
    }

    public function save(): void
    {
        if (! $this->exigirValidador()) {
            return;
        }

        $this->validate([
            'form.procesador_id' => 'nullable|exists:procesadores,id',
            'form.ram_id' => 'nullable|exists:rams,id',
            'form.almacenamiento_id' => 'nullable|exists:almacenamientos,id',
            'form.tipo_disco_id' => 'nullable|exists:tipos_disco,id',
            'form.sistema_operativo_id' => 'nullable|exists:sistemas_operativos,id',
            'form.marcar_validado' => 'boolean',
        ]);

        $asset = $this->computoQuery()->findOrFail($this->editingId);
        $validar = ! empty($this->form['marcar_validado']);

        $nuevos = [];

        foreach (Asset::CAMPOS_FICHA_TECNICA as $campo) {
            $nuevos[$campo] = $this->form[$campo] ?? null;
        }

        $log = app(RegistradorValidacion::class)->registrar(
            $asset,
            $nuevos,
            $validar ? RegistradorValidacion::ACCION_VALIDACION : RegistradorValidacion::ACCION_CAPTURA,
            $validar,
        );

        $this->cancelEdit();

        if ($log === null) {
            session()->flash('status', "Sin cambios en {$asset->codigo}: no se registró nada.");

            return;
        }

        $cuantos = count($log->cambios ?? []);
        $detalle = $cuantos > 0 ? "{$cuantos} dato(s) cambiado(s)" : 'sin cambios en los datos';

        session()->flash('status', $validar
            ? "Se validó físicamente {$asset->codigo} ({$detalle}) y quedó registrado en la bitácora."
            : "Se guardó la ficha técnica de {$asset->codigo} ({$detalle}) y quedó registrado en la bitácora.");
    }

    /**
     * Validación rápida: confirma, sin abrir la captura, que los datos que ya tiene el
     * activo son correctos. Deja la validación física, la bitácora y "Fecha de Validación" /
     * "Validado por" igual que una validación hecha desde el lápiz, sin cambios en los datos.
     * Solo aplica a un activo con los 5 datos completos: lo que falta se captura primero.
     */
    public function validarRapido(int $id): void
    {
        if (! $this->exigirValidador()) {
            return;
        }

        $asset = $this->computoQuery()->findOrFail($id);

        $faltan = collect(RegistradorValidacion::CAMPOS)
            ->filter(fn ($def, $campo) => $asset->{$campo} === null)
            ->map(fn ($def) => $def[0])
            ->values();

        if ($faltan->isNotEmpty()) {
            session()->flash('error', "No se puede validar {$asset->codigo} sin cambios: faltan {$faltan->implode(', ')}. Captúralos primero con el lápiz.");

            return;
        }

        app(RegistradorValidacion::class)->registrar($asset, [], RegistradorValidacion::ACCION_VALIDACION, true);

        session()->flash('status', "Se validó físicamente {$asset->codigo} (sin cambios en los datos) y quedó registrado en la bitácora.");
    }

    /** Devuelve el activo a "sin validar": la importación del Excel vuelve a poder actualizar su ficha técnica. */
    public function quitarValidacion(int $id): void
    {
        if (! $this->exigirValidador()) {
            return;
        }

        if (! app(RegistradorValidacion::class)->puedeQuitarValidacion(auth()->user())) {
            session()->flash('error', (new SinPermisoParaQuitarValidacionException())->getMessage());

            return;
        }

        $asset = $this->computoQuery()->findOrFail($id);

        app(RegistradorValidacion::class)->registrar($asset, [], RegistradorValidacion::ACCION_QUITAR_VALIDACION);

        session()->flash('status', "Se quitó la validación física de {$asset->codigo} y quedó registrado en la bitácora.");
    }

    // ---------------------------------------------------------------- historial (bitácora)

    public function verHistorial(int $id): void
    {
        $this->historialAssetId = $this->computoQuery()->findOrFail($id)->id;
        $this->showHistorial = true;
    }

    public function cerrarHistorial(): void
    {
        $this->showHistorial = false;
        $this->historialAssetId = null;
    }

    // ---------------------------------------------------------------- acción por lote

    /** Marca / desmarca todos los activos de la página actual. */
    public function toggleSelectPage(array $ids): void
    {
        $ids = array_map('intval', $ids);
        $actuales = array_map('intval', $this->selected);

        $this->selected = count(array_diff($ids, $actuales)) === 0
            ? array_values(array_diff($actuales, $ids))
            : array_values(array_unique(array_merge($actuales, $ids)));
    }

    public function clearSelection(): void
    {
        $this->selected = [];
    }

    /**
     * Asigna el mismo tipo de disco a los activos marcados. No cuenta como
     * validación física (es una asignación en bloque, p. ej. por capacidad) y
     * los activos ya validados se respetan: no se tocan.
     */
    public function aplicarTipoDiscoLote(): void
    {
        if (! $this->exigirValidador()) {
            return;
        }

        $this->validate([
            'bulkTipoDiscoId' => 'required|exists:tipos_disco,id',
            'selected' => 'required|array|min:1',
        ], [
            'bulkTipoDiscoId.required' => 'Elige el tipo de disco que se va a asignar.',
            'selected.required' => 'Marca al menos un activo.',
            'selected.min' => 'Marca al menos un activo.',
        ]);

        $ids = array_map('intval', $this->selected);
        $registrador = app(RegistradorValidacion::class);

        $omitidos = 0;
        $sinCambio = 0;
        $actualizados = 0;

        // Un registro de bitácora por activo (con su antes → después), todos o ninguno.
        DB::transaction(function () use ($ids, $registrador, &$omitidos, &$sinCambio, &$actualizados) {
            foreach ($this->computoQuery()->whereIn('id', $ids)->get() as $asset) {
                if ($asset->estaValidadoFisicamente()) {
                    $omitidos++;

                    continue;
                }

                $log = $registrador->registrar($asset, ['tipo_disco_id' => $this->bulkTipoDiscoId], RegistradorValidacion::ACCION_LOTE);

                $log === null ? $sinCambio++ : $actualizados++;
            }
        });

        $this->selected = [];
        $this->bulkTipoDiscoId = null;

        session()->flash('status', "Tipo de disco asignado a {$actualizados} activo(s) y registrado en la bitácora"
            .($sinCambio > 0 ? "; {$sinCambio} ya lo tenían" : '')
            .($omitidos > 0 ? "; {$omitidos} ya validado(s) físicamente se omitieron" : '').'.');
    }

    public function render()
    {
        $records = $this->filteredQuery()
            ->with([
                'tipoEquipo', 'marca', 'modelo', 'procesador', 'ram', 'almacenamiento', 'tipoDisco',
                'sistemaOperativo', 'validadoFisicamentePor', 'compliance.validadoPor',
                'assignments' => fn ($q) => $q->whereNull('fecha_devolucion')->with('empleado'),
            ])
            ->orderBy('codigo')
            ->paginate(25);

        $historialAsset = $this->historialAssetId ? Asset::find($this->historialAssetId) : null;

        return view('gestionti::livewire.inventarios.validacion-activos', [
            'records' => $records,
            'historialAsset' => $historialAsset,
            'puedeValidar' => app(RegistradorValidacion::class)->puedeValidar(auth()->user()),
            'puedeQuitar' => app(RegistradorValidacion::class)->puedeQuitarValidacion(auth()->user()),
            'historial' => $historialAsset
                ? $historialAsset->validationLogs()->limit(100)->get()
                : collect(),
            'resumen' => $this->resumen(),
            'tipoEquipoOptions' => TipoEquipo::where('activo', true)->whereNotIn('nombre', self::TIPOS_SIN_FICHA)->orderBy('nombre')->get(),
            'ubicacionOptions' => Ubicacion::where('activo', true)->orderBy('nombre')->get(),
            'empresaOptions' => Empresa::where('activo', true)->orderBy('nombre_comercial')->get(),
            'procesadorOptions' => Procesador::where('activo', true)->orderBy('nombre')->get(),
            'ramOptions' => Ram::where('activo', true)->orderBy('nombre')->get(),
            'almacenamientoOptions' => Almacenamiento::where('activo', true)->orderBy('nombre')->get(),
            'tipoDiscoOptions' => TipoDisco::where('activo', true)->orderBy('nombre')->get(),
            'sistemaOperativoOptions' => SistemaOperativo::where('activo', true)->orderBy('nombre')->get(),
        ]);
    }
}
