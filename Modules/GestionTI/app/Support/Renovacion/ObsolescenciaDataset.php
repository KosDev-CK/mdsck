<?php

namespace Modules\GestionTI\Support\Renovacion;

use Carbon\CarbonInterface;
use Illuminate\Support\Str;
use Modules\GestionTI\Models\Asset;
use Modules\GestionTI\Models\TipoEquipo;

/**
 * Arma, desde la BD viva, el listado de equipos de cómputo con su evaluación
 * de obsolescencia (ver `ObsolescenciaCalculator`). Se ejecuta en cada apertura
 * de la pantalla y en cada clic de "Actualizar", así que cualquier cambio de
 * ficha técnica, validación, asignación o catálogo se refleja sin importar nada.
 */
class ObsolescenciaDataset
{
    /** Tipos de equipo que cuentan como "cómputo" (se compara sin acentos ni mayúsculas). */
    public const TIPOS_COMPUTO = ['laptop', 'portatil', 'pc de escritorio', 'sobremesa', 'desktop', 'mini pc'];

    /** Estatus que sale del parque vigente. */
    private const ESTATUS_EXCLUIDOS = ['baja'];

    /**
     * @return list<array<string, mixed>>
     */
    public static function construir(?CarbonInterface $hoy = null): array
    {
        $hoy ??= now();

        $tipoIds = TipoEquipo::query()->get(['id', 'nombre'])
            ->filter(fn ($t) => in_array(Str::lower(Str::ascii(trim($t->nombre))), self::TIPOS_COMPUTO, true))
            ->pluck('id');

        if ($tipoIds->isEmpty()) {
            return [];
        }

        $filas = [];

        Asset::query()
            ->whereIn('tipo_equipo_id', $tipoIds)
            ->whereDoesntHave('estatus', fn ($q) => $q->whereIn('codigo', self::ESTATUS_EXCLUIDOS))
            ->with([
                'tipoEquipo:id,nombre',
                'marca:id,nombre',
                'modelo:id,nombre',
                'procesador:id,nombre',
                'ram:id,nombre',
                'almacenamiento:id,nombre',
                'tipoDisco:id,nombre',
                'sistemaOperativo:id,nombre',
                'ubicacionActual:id,nombre,lugar_entrega_id',
                'ubicacionActual.lugarEntrega:id,nombre',
                'assignments' => fn ($q) => $q->whereNull('fecha_devolucion')->latest('fecha_asignacion')->latest('id'),
                'assignments.empleado:id,numero_empleado,nombre,area_id,ubicacion_id,empresa_id',
                'assignments.empleado.area:id,nombre',
                'assignments.empleado.empresa:id,razon_social,nombre_comercial',
                'assignments.empleado.ubicacion:id,nombre,lugar_entrega_id',
                'assignments.empleado.ubicacion.lugarEntrega:id,nombre',
            ])
            ->orderBy('id')
            ->chunkById(500, function ($assets) use (&$filas, $hoy) {
                foreach ($assets as $asset) {
                    $filas[] = self::fila($asset, $hoy);
                }
            });

        return $filas;
    }

    /** "512 Gb" + "SSD" → "512 Gb SSD", sin repetir el tipo si el catálogo ya lo trae ("256 Gb SSD"). */
    private static function textoDisco(?string $capacidad, ?string $tipo): string
    {
        $capacidad = trim((string) $capacidad);
        $tipo = trim((string) $tipo);

        if ($tipo === '' || stripos($capacidad, $tipo) !== false) {
            return $capacidad;
        }

        return trim($capacidad.' '.$tipo);
    }

    /** @return array<string, mixed> */
    private static function fila(Asset $asset, CarbonInterface $hoy): array
    {
        $asignacion = $asset->assignments->first();
        $empleado = $asignacion?->empleado;
        // Dónde "vive" el equipo: la ubicación del empleado que lo tiene; si está sin asignar, la del activo.
        $ubicacion = $empleado?->ubicacion ?? $asset->ubicacionActual;

        $eval = ObsolescenciaCalculator::evaluar(
            $asset->fecha_alta_stock ? \Illuminate\Support\Carbon::parse($asset->fecha_alta_stock) : null,
            $asset->ram?->nombre,
            $asset->almacenamiento?->nombre,
            $asset->tipoDisco?->nombre,
            $asset->sistemaOperativo?->nombre,
            $hoy,
        );

        return [
            'aid' => $asset->id,
            'cod' => $asset->codigo,
            'id' => $empleado?->numero_empleado ?? '',
            'nom' => $empleado?->nombre ?? 'Sin asignar',
            'emp' => $empleado?->empresa?->nombre_comercial ?: ($empleado?->empresa?->razon_social ?? ''),
            'area' => $empleado?->area?->nombre ?? '',
            'ub' => $ubicacion?->nombre ?? '',
            'loc' => $ubicacion?->lugarEntrega?->nombre ?? ($ubicacion?->nombre ?? ''),
            'tipo' => $asset->tipoEquipo?->nombre ?? '',
            'marca' => $asset->marca?->nombre ?? '',
            'mod' => $asset->modelo?->nombre ?? '',
            'proc' => $asset->procesador?->nombre ?? '',
            'ram' => $asset->ram?->nombre ?? '',
            'disco' => self::textoDisco($asset->almacenamiento?->nombre, $asset->tipoDisco?->nombre),
            'so' => ObsolescenciaCalculator::nombreSoCorto($eval['socat'], $asset->sistemaOperativo?->nombre),
            'serie' => $asset->numero_serie ?? '',
        ] + $eval;
    }
}
