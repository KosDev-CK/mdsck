<?php

namespace Modules\GestionTI\Concerns;

use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/**
 * "Fusionar duplicados" — compartido por las pantallas de catálogos
 * config-driven (Nucleo/Compras/Inventario) que declaran una clave
 * `mergeReferences` en su `catalogos()` para la pestaña actual. Cada entrada
 * de `mergeReferences` es `['model' => FQCN, 'column' => 'fk_column']` — toda
 * otra tabla del módulo que tiene una FK apuntando a este catálogo (ver el
 * mapeo completo documentado en docs/gestionti-progreso.md).
 *
 * Se pueden marcar VARIOS registros a eliminar y UNO solo que se conserva:
 * todas las referencias de los marcados se repuntan al conservado y los
 * marcados se borran, todo en una sola transacción (si algo falla no se
 * fusiona nada).
 *
 * Requiere que la clase anfitriona tenga: `public string $tab`, un método
 * `catalogos(): array` con la config por pestaña (incluyendo `model`,
 * `label`, `orderBy` y, opcionalmente, `mergeReferences`).
 */
trait MergesCatalogDuplicates
{
    public bool $showMergeModal = false;

    /** @var array<int, int|string> Ids de los registros que se eliminan (varios). */
    public array $mergeDeleteIds = [];

    public ?int $mergeKeepId = null;

    public function openMerge(): void
    {
        $this->mergeDeleteIds = [];
        $this->mergeKeepId = null;
        $this->resetValidation();
        $this->showMergeModal = true;
    }

    public function cancelMerge(): void
    {
        $this->showMergeModal = false;
        $this->mergeDeleteIds = [];
        $this->mergeKeepId = null;
        $this->resetValidation();
    }

    /**
     * El registro que se conserva nunca puede estar también entre los que se
     * eliminan: al elegirlo como "conservar" se desmarca de la lista.
     */
    public function updatedMergeKeepId($value): void
    {
        $keep = $value === '' || $value === null ? null : (int) $value;
        $this->mergeKeepId = $keep;
        $this->mergeDeleteIds = array_values(array_filter(
            $this->mergeDeleteIds,
            fn ($id) => (int) $id !== $keep
        ));
    }

    /** Marca como "a eliminar" todos los registros visibles (según el filtro), salvo el que se conserva. */
    public function selectAllVisibleForMerge(array $ids): void
    {
        $this->mergeDeleteIds = collect($this->mergeDeleteIds)
            ->merge($ids)
            ->map(fn ($id) => (int) $id)
            ->reject(fn ($id) => $id === $this->mergeKeepId)
            ->unique()
            ->values()
            ->all();
    }

    public function clearMergeSelection(): void
    {
        $this->mergeDeleteIds = [];
    }

    /**
     * Fusiona: repunta toda referencia configurada de cada registro "a
     * eliminar" hacia el "que se conserva" y BORRA (no desactiva) los
     * duplicados — "que quede solo 1 registro" es literal, desactivar no lo
     * cumple.
     */
    public function confirmMerge(): void
    {
        $config = $this->catalogos()[$this->tab];
        $table = (new $config['model'])->getTable();

        $this->mergeDeleteIds = array_values(array_unique(array_map('intval', $this->mergeDeleteIds)));

        $this->validate([
            'mergeDeleteIds' => ['required', 'array', 'min:1'],
            'mergeDeleteIds.*' => ['integer', "exists:{$table},id", Rule::notIn([$this->mergeKeepId])],
            'mergeKeepId' => ['required', 'integer', "exists:{$table},id"],
        ], [
            'mergeDeleteIds.required' => 'Marca al menos un registro a eliminar.',
            'mergeDeleteIds.min' => 'Marca al menos un registro a eliminar.',
            'mergeDeleteIds.*.not_in' => 'El registro que se conserva no puede estar entre los que se eliminan.',
            'mergeKeepId.required' => 'Selecciona el registro que se conserva.',
        ]);

        $deleteIds = $this->mergeDeleteIds;
        $keepId = (int) $this->mergeKeepId;

        $deleteLabels = collect($deleteIds)
            ->map(fn ($id) => $this->mergeOptionLabel($config['model']::findOrFail($id)))
            ->all();
        $keepLabel = $this->mergeOptionLabel($config['model']::findOrFail($keepId));

        $reassigned = 0;

        DB::transaction(function () use ($config, $deleteIds, $keepId, &$reassigned) {
            foreach ($deleteIds as $deleteId) {
                foreach ($config['mergeReferences'] ?? [] as $reference) {
                    $reassigned += $reference['model']::where($reference['column'], $deleteId)
                        ->update([$reference['column'] => $keepId]);
                }

                $config['model']::findOrFail($deleteId)->delete();
            }
        });

        $this->showMergeModal = false;
        $this->mergeDeleteIds = [];
        $this->mergeKeepId = null;

        $eliminados = count($deleteLabels) === 1
            ? "se eliminó \"{$deleteLabels[0]}\""
            : 'se eliminaron '.count($deleteLabels).' registros ("'.implode('", "', $deleteLabels).'")';

        session()->flash('status', "Fusión completa: {$eliminados} y se conservó \"{$keepLabel}\". Se repuntaron {$reassigned} referencias.");
    }

    /**
     * Etiqueta legible de un registro para la lista de fusión y el
     * `wire:confirm` — reutiliza el mismo criterio "nombre visible" de cada
     * catálogo (nombre comercial, código+nombre, o nombre simple).
     */
    public function mergeOptionLabel($record): string
    {
        if (! $record) {
            return '';
        }

        if (isset($record->nombre_comercial)) {
            return (string) $record->nombre_comercial;
        }

        if (isset($record->codigo) && isset($record->nombre)) {
            return "{$record->codigo} — {$record->nombre}";
        }

        if (isset($record->codigo) && isset($record->descripcion)) {
            return "{$record->codigo} — {$record->descripcion}";
        }

        return (string) ($record->nombre ?? $record->codigo ?? "#{$record->id}");
    }
}
