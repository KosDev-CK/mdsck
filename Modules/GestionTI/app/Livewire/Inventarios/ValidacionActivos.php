<?php

namespace Modules\GestionTI\Livewire\Inventarios;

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

    public string $estadoFilter = 'pendientes';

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

    public function openEdit(int $id): void
    {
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
        $this->validate([
            'form.procesador_id' => 'nullable|exists:procesadores,id',
            'form.ram_id' => 'nullable|exists:rams,id',
            'form.almacenamiento_id' => 'nullable|exists:almacenamientos,id',
            'form.tipo_disco_id' => 'nullable|exists:tipos_disco,id',
            'form.sistema_operativo_id' => 'nullable|exists:sistemas_operativos,id',
            'form.marcar_validado' => 'boolean',
        ]);

        $asset = $this->computoQuery()->findOrFail($this->editingId);

        $datos = [];

        foreach (Asset::CAMPOS_FICHA_TECNICA as $campo) {
            $valor = $this->form[$campo] ?? null;
            $datos[$campo] = $valor === '' ? null : $valor;
        }

        if (! empty($this->form['marcar_validado'])) {
            $datos['validacion_fisica_at'] = now();
            $datos['validacion_fisica_por_user_id'] = auth()->id();
        }

        $asset->update($datos);

        $this->cancelEdit();
        session()->flash('status', empty($datos['validacion_fisica_at'])
            ? "Se guardó la ficha técnica de {$asset->codigo} (sin marcarla como validada)."
            : "Se guardó y validó físicamente {$asset->codigo}.");
    }

    /** Devuelve el activo a "sin validar": la importación del Excel vuelve a poder actualizar su ficha técnica. */
    public function quitarValidacion(int $id): void
    {
        $asset = $this->computoQuery()->findOrFail($id);
        $asset->update(['validacion_fisica_at' => null, 'validacion_fisica_por_user_id' => null]);

        session()->flash('status', "Se quitó la validación física de {$asset->codigo}.");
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
        $this->validate([
            'bulkTipoDiscoId' => 'required|exists:tipos_disco,id',
            'selected' => 'required|array|min:1',
        ], [
            'bulkTipoDiscoId.required' => 'Elige el tipo de disco que se va a asignar.',
            'selected.required' => 'Marca al menos un activo.',
            'selected.min' => 'Marca al menos un activo.',
        ]);

        $ids = array_map('intval', $this->selected);

        $objetivo = $this->computoQuery()->whereIn('id', $ids);
        $omitidos = (clone $objetivo)->whereNotNull('validacion_fisica_at')->count();
        $actualizados = $objetivo->whereNull('validacion_fisica_at')->update(['tipo_disco_id' => $this->bulkTipoDiscoId]);

        $this->selected = [];
        $this->bulkTipoDiscoId = null;

        session()->flash('status', "Tipo de disco asignado a {$actualizados} activo(s)"
            .($omitidos > 0 ? " ({$omitidos} ya validado(s) físicamente se omitieron)." : '.'));
    }

    public function render()
    {
        $records = $this->filteredQuery()
            ->with([
                'tipoEquipo', 'marca', 'modelo', 'procesador', 'ram', 'almacenamiento', 'tipoDisco',
                'sistemaOperativo', 'validadoFisicamentePor',
                'assignments' => fn ($q) => $q->whereNull('fecha_devolucion')->with('empleado'),
            ])
            ->orderBy('codigo')
            ->paginate(25);

        return view('gestionti::livewire.inventarios.validacion-activos', [
            'records' => $records,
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
