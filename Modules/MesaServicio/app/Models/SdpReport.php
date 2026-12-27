<?php

namespace Modules\MesaServicio\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

class SdpReport extends Model
{
    /**
     * Zona de los reportes: días, semanas y meses se cortan a medianoche de
     * México. La app y las fechas guardadas están en UTC, así que hay que
     * convertir a UTC antes de consultar (la consulta no convierte zonas).
     */
    public const ZONA_HORARIA = 'America/Mexico_City';

    public const TIPO_DIARIO = 'diario';

    public const TIPO_SEMANAL = 'semanal';

    public const TIPO_MENSUAL = 'mensual';

    /** Foto de todo lo pendiente, generada bajo demanda; `periodo` = día anterior a la emisión. */
    public const TIPO_BACKLOG = 'backlog';

    protected $table = 'sdp_reports';

    protected $fillable = [
        'tipo',
        'periodo',
        'ruta_archivo',
        'resumen_metricas',
        'generado_en',
    ];

    protected $casts = [
        'periodo' => 'date',
        'resumen_metricas' => 'array',
        'generado_en' => 'datetime',
    ];

    public function scopeDiarios(Builder $query): Builder
    {
        return $query->where('tipo', self::TIPO_DIARIO);
    }

    public function scopeSemanales(Builder $query): Builder
    {
        return $query->where('tipo', self::TIPO_SEMANAL);
    }

    public function scopeMensuales(Builder $query): Builder
    {
        return $query->where('tipo', self::TIPO_MENSUAL);
    }

    /**
     * Periodo para mostrar en pantalla según el tipo de cierre: la fecha
     * (diario), el rango lunes–domingo (semanal, `periodo` es el lunes) o el
     * mes y año (mensual). El locale 'es' se fija explícito para que no
     * dependa del locale de la petición.
     */
    public function periodoLegible(): string
    {
        return match ($this->tipo) {
            self::TIPO_SEMANAL => $this->periodo->format('d/m/Y').' – '.$this->periodo->copy()->addDays(6)->format('d/m/Y'),
            self::TIPO_MENSUAL => Str::ucfirst($this->periodo->copy()->locale('es')->translatedFormat('F Y')),
            self::TIPO_BACKLOG => 'Al '.$this->periodo->format('d/m/Y'),
            default => $this->periodo->format('d/m/Y'),
        };
    }

    /**
     * Nombre de archivo sugerido para la descarga (no necesariamente el mismo
     * que el basename de `ruta_archivo`, aunque hoy coincide).
     */
    public function downloadFilename(): string
    {
        return "cierre-{$this->tipo}-{$this->periodo->format('Y-m-d')}.xlsx";
    }
}
