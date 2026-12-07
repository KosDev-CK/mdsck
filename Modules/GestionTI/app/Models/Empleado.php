<?php

namespace Modules\GestionTI\Models;

use Illuminate\Database\Eloquent\Model;

class Empleado extends Model
{
    public const NIVEL_DIRECTOR_EJECUTIVO = 'director_ejecutivo';

    public const NIVEL_DIRECTOR = 'director';

    public const NIVEL_JEFE_GERENTE = 'jefe_gerente';

    /** Niveles directivos para la reportería, de mayor a menor (nulo = colaborador). */
    public const NIVELES = [
        self::NIVEL_DIRECTOR_EJECUTIVO => 'Director ejecutivo',
        self::NIVEL_DIRECTOR => 'Director',
        self::NIVEL_JEFE_GERENTE => 'Jefe / Gerente',
    ];

    /**
     * Quien aún no tiene número de empleado corporativo (o no lo da) usa un
     * número provisional desde aquí; al llegar el real se edita el
     * `numero_empleado` del mismo registro y las asignaciones se conservan.
     */
    public const NUMERO_PROVISIONAL_DESDE = 999000;

    protected $fillable = [
        'numero_empleado', 'nivel_jerarquico', 'nombre', 'correo', 'rfc', 'puesto_id', 'area_id',
        'ubicacion_id', 'unidad_negocio_id', 'empresa_id', 'jefe_inmediato_id',
        'director_id', 'director_ejecutivo_id', 'activo',
    ];

    protected $casts = [
        'activo' => 'boolean',
    ];

    public function nivelLabel(): ?string
    {
        return self::NIVELES[$this->nivel_jerarquico] ?? null;
    }

    public static function esNumeroProvisional(?string $numero): bool
    {
        $numero = trim((string) $numero);

        return $numero !== '' && ctype_digit($numero) && (int) $numero >= self::NUMERO_PROVISIONAL_DESDE;
    }

    public function esProvisional(): bool
    {
        return self::esNumeroProvisional($this->numero_empleado);
    }

    /** Siguiente número provisional libre: 999001, 999002... */
    public static function siguienteNumeroProvisional(): string
    {
        $max = static::query()
            ->whereRaw('LENGTH(numero_empleado) >= 6')
            ->pluck('numero_empleado')
            ->filter(fn ($numero) => self::esNumeroProvisional($numero))
            ->map(fn ($numero) => (int) $numero)
            ->max();

        return (string) (max(self::NUMERO_PROVISIONAL_DESDE, (int) $max) + 1);
    }

    /** Nombre comparable: sin acentos, minúsculas y espacios (incluido NBSP) colapsados. */
    public static function normalizarNombre(?string $nombre): string
    {
        $nombre = preg_replace('/[\s\x{00A0}]+/u', ' ', (string) $nombre);

        return mb_strtolower(trim(\Illuminate\Support\Str::ascii((string) $nombre)));
    }

    public function puesto()
    {
        return $this->belongsTo(Puesto::class);
    }

    public function area()
    {
        return $this->belongsTo(Area::class);
    }

    public function ubicacion()
    {
        return $this->belongsTo(Ubicacion::class);
    }

    public function unidadNegocio()
    {
        return $this->belongsTo(UnidadNegocio::class);
    }

    public function empresa()
    {
        return $this->belongsTo(Empresa::class);
    }

    public function jefeInmediato()
    {
        return $this->belongsTo(Empleado::class, 'jefe_inmediato_id');
    }

    public function director()
    {
        return $this->belongsTo(Empleado::class, 'director_id');
    }

    public function directorEjecutivo()
    {
        return $this->belongsTo(Empleado::class, 'director_ejecutivo_id');
    }

    public function assetAssignments()
    {
        return $this->hasMany(AssetAssignment::class);
    }

    public function tickets()
    {
        return $this->hasMany(Ticket::class);
    }
}
