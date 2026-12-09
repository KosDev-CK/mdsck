<?php

namespace Modules\GestionTI\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

/**
 * Tipo de disco del activo (SSD, NVMe o mecánico). Es independiente del catálogo
 * de Almacenamiento (que describe la capacidad, p. ej. "512 Gb"): así se puede
 * reportar y validar el tipo de disco aunque la capacidad venga sin él.
 */
class TipoDisco extends Model
{
    protected $table = 'tipos_disco';

    protected $fillable = ['nombre', 'activo'];

    protected $casts = [
        'activo' => 'boolean',
    ];

    public const SSD = 'SSD';

    public const NVME = 'NVMe';

    public const MECANICO = 'Mecánico (HDD)';

    /** Valores que trae el catálogo desde el inicio. */
    public const BASE = [self::SSD, self::NVME, self::MECANICO];

    /**
     * Deduce el tipo de disco a partir del texto de capacidad que escribe el
     * Excel ("256 Gb SSD", "512 NVMe", "1 TB HDD"...). Devuelve el nombre del
     * tipo del catálogo, o null si el texto no dice el tipo (p. ej. "500 Gb"):
     * en ese caso NO se adivina, se deja vacío para asignarlo al validar.
     * Cuando hay varios discos ("256 Gb SSD | 1000 Gb") manda el primero con tipo.
     */
    public static function detectar(?string $texto): ?string
    {
        $t = Str::lower(Str::ascii((string) $texto));

        if ($t === '') {
            return null;
        }

        if (preg_match('/nvme|m\.2/', $t)) {
            return self::NVME;
        }

        if (preg_match('/ssd|solido/', $t)) {
            return self::SSD;
        }

        if (preg_match('/\bhdd\b|mecanic|\bhd\b/', $t)) {
            return self::MECANICO;
        }

        return null;
    }
}
