<?php

namespace Modules\GestionTI\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Modules\GestionTI\Models\Almacenamiento;
use Modules\GestionTI\Models\ArticuloSolicitud;
use Modules\GestionTI\Models\Asset;
use Modules\GestionTI\Models\AssetAssignment;
use Modules\GestionTI\Models\Procesador;
use Modules\GestionTI\Models\Ram;
use Modules\GestionTI\Models\SistemaOperativo;
use Modules\GestionTI\Support\ClaveCatalogo;
use Modules\GestionTI\Support\FormatoEspecificacion;

/**
 * Deja los catálogos de especificaciones (procesador, RAM, almacenamiento, sistema operativo)
 * con nombres uniformes ("4.00 Gb" → "4 GB", "250 Gb (SSD)" → "250 GB SSD", "W 11" → "W11"),
 * ver `FormatoEspecificacion`.
 *
 * - Renombra el valor cuando solo cambia el formato.
 * - Si dos valores quedan iguales ("250 Gb SSD" y "250 Gb (SSD)"), los FUSIONA: repunta
 *   activos / artículos / asignaciones al que más se usa y elimina el sobrante.
 * - No toca valores con typos o capacidades raras: los lista al final para revisarlos a mano
 *   en Catálogos de Inventario.
 *
 * Idempotente (una segunda corrida no encuentra nada que cambiar). `--dry-run` calcula y muestra
 * todo dentro de una transacción que se revierte.
 */
class NormalizarCatalogosEspecificacionesCommand extends Command
{
    protected $signature = 'gestionti:normalizar-catalogos-especificaciones {--dry-run : Muestra los cambios sin guardarlos}';

    protected $description = 'Unifica el formato de los nombres de Procesador, RAM, Almacenamiento y Sistema Operativo (renombra y fusiona equivalentes).';

    /** catálogo => [modelo, etiqueta, referencias [modelo, columna]] */
    private function catalogos(): array
    {
        return [
            FormatoEspecificacion::PROCESADOR => [Procesador::class, 'Procesador', [[ArticuloSolicitud::class, 'procesador_id'], [Asset::class, 'procesador_id']]],
            FormatoEspecificacion::RAM => [Ram::class, 'RAM', [[ArticuloSolicitud::class, 'ram_id'], [Asset::class, 'ram_id']]],
            FormatoEspecificacion::ALMACENAMIENTO => [Almacenamiento::class, 'Almacenamiento', [[ArticuloSolicitud::class, 'almacenamiento_id'], [Asset::class, 'almacenamiento_id']]],
            FormatoEspecificacion::SISTEMA_OPERATIVO => [SistemaOperativo::class, 'Sistema operativo', [[Asset::class, 'sistema_operativo_id'], [AssetAssignment::class, 'sistema_operativo_id']]],
        ];
    }

    public function handle(): int
    {
        $dryRun = (bool) $this->option('dry-run');
        $filas = [];
        $renombrados = 0;
        $fusionados = 0;
        $aRevisar = [];
        $raros = [];

        DB::beginTransaction();

        try {
            foreach ($this->catalogos() as $catalogo => [$modelClass, $etiqueta, $referencias]) {
                $grupos = [];

                foreach ($modelClass::query()->orderBy('id')->get(['id', 'nombre']) as $fila) {
                    $grupos[ClaveCatalogo::de(FormatoEspecificacion::visible($catalogo, $fila->nombre))][] = $fila;
                }

                foreach ($grupos as $miembros) {
                    // Se conserva el valor más usado (y, a igualdad, el más antiguo).
                    $usos = array_map(fn ($m) => $this->usos($referencias, $m->id), $miembros);
                    $mejor = array_keys($usos, max($usos))[0];
                    $keeper = $miembros[$mejor];
                    $destino = FormatoEspecificacion::visible($catalogo, $keeper->nombre);

                    foreach ($miembros as $i => $miembro) {
                        if ($miembro->id === $keeper->id) {
                            continue;
                        }

                        foreach ($referencias as [$refModel, $columna]) {
                            $refModel::query()->where($columna, $miembro->id)->update([$columna => $keeper->id]);
                        }

                        $modelClass::query()->whereKey($miembro->id)->delete();
                        $fusionados++;
                        $filas[] = [$etiqueta, $miembro->nombre, $destino, 'Fusionar', $usos[$i]];
                    }

                    if ($keeper->nombre !== $destino) {
                        $modelClass::query()->whereKey($keeper->id)->update(['nombre' => $destino]);
                        $renombrados++;
                        $filas[] = [$etiqueta, $keeper->nombre, $destino, 'Renombrar', $usos[$mejor]];
                    }
                }

                if ($catalogo === FormatoEspecificacion::RAM || $catalogo === FormatoEspecificacion::ALMACENAMIENTO) {
                    foreach ($modelClass::query()->orderBy('nombre')->get(['id', 'nombre']) as $fila) {
                        $usos = $this->usos($referencias, $fila->id);

                        if (! FormatoEspecificacion::esCapacidadEstandar($fila->nombre, $catalogo === FormatoEspecificacion::ALMACENAMIENTO)) {
                            $aRevisar[] = [$etiqueta, $fila->nombre, $usos];
                        } elseif ($usos > 0 && $usos <= 2) {
                            $raros[] = [$etiqueta, $fila->nombre, $usos];
                        }
                    }
                }
            }

            $dryRun ? DB::rollBack() : DB::commit();
        } catch (\Throwable $e) {
            DB::rollBack();
            throw $e;
        }

        if ($filas !== []) {
            $this->table(['Catálogo', 'Antes', 'Después', 'Acción', 'Usos'], $filas);
        }

        $this->info(($dryRun ? 'DRY-RUN — no se guardó nada. ' : 'Listo. ').sprintf('Renombrados: %d · Fusionados: %d.', $renombrados, $fusionados));

        if ($aRevisar !== []) {
            $this->newLine();
            $this->warn('Valores que NO tienen formato estándar (¿typos o capacidades raras?) — revisar a mano en Catálogos de Inventario:');
            $this->table(['Catálogo', 'Valor', 'Usos'], $aRevisar);
        }

        if ($raros !== []) {
            $this->newLine();
            $this->line('Valores con formato correcto pero usados por 1-2 equipos (por si alguno es un typo de capacidad, p. ej. "5121 GB SSD"):');
            $this->table(['Catálogo', 'Valor', 'Usos'], $raros);
        }

        return self::SUCCESS;
    }

    private function usos(array $referencias, int $id): int
    {
        return (int) array_sum(array_map(fn ($r) => $r[0]::query()->where($r[1], $id)->count(), $referencias));
    }
}
