<?php

namespace Modules\GestionTI\Support\Renovacion;

use Carbon\CarbonInterface;
use Illuminate\Support\Str;

/**
 * Reglas de puntaje de obsolescencia de hardware (las mismas del dashboard de
 * renovación tecnológica en Excel/HTML) — lógica pura, sin BD: recibe los
 * textos del catálogo de un activo y devuelve factores, puntaje, prioridad y
 * motivos. Mantener aquí cualquier ajuste de reglas (y en la pantalla
 * "Renovación Tecnológica" → tarjeta "Metodología", que las explica al usuario).
 *
 * Un dato faltante (fecha, RAM, capacidad de disco o S.O.) suma 1 punto y se
 * marca "sin dato". El tipo de disco desconocido NO suma (el sistema no lo
 * adivina: se asigna al validar el equipo, ver `TipoDisco::detectar`).
 */
class ObsolescenciaCalculator
{
    public const BANDAS = ['< 3 años', '3 - 5 años', '5 - 8 años', '8 - 10 años', '> 10 años', 'Sin fecha'];

    public const PRIORIDADES = ['P1', 'P2', 'P3', 'P4', 'OK'];

    /**
     * @return array{ant: ?float, band: string, pts: int, prio: string, motivos: string, f_hdd: int, f_ram: int, f_disco: int, f_so: int, home: bool, socat: string, rcat: string, dcap: string, dtipo: string}
     */
    public static function evaluar(
        ?CarbonInterface $fechaAdquisicion,
        ?string $ram,
        ?string $almacenamiento,
        ?string $tipoDisco,
        ?string $sistemaOperativo,
        ?CarbonInterface $hoy = null,
    ): array {
        $hoy ??= now();
        $pts = 0;
        $motivos = [];
        $forzarP1 = false;

        // --- Antigüedad ---
        $ant = null;
        if ($fechaAdquisicion !== null) {
            $ant = round(max(0, $fechaAdquisicion->floatDiffInYears($hoy)), 1);
        }

        if ($ant === null) {
            $band = 'Sin fecha';
            $pts += 1;
            $motivos[] = 'Sin fecha de adquisición';
        } else {
            [$band, $p] = match (true) {
                $ant < 3 => ['< 3 años', 0],
                $ant < 5 => ['3 - 5 años', 1],
                $ant < 8 => ['5 - 8 años', 2],
                $ant <= 10 => ['8 - 10 años', 4],
                default => ['> 10 años', 6],
            };
            $pts += $p;
            if ($p > 0) {
                $motivos[] = 'Antigüedad '.str_replace(' años', '', $band).' a';
            }
            if ($band === '> 10 años') {
                $forzarP1 = true;
            }
        }

        $ficha = self::evaluarFicha($ram, $almacenamiento, $tipoDisco, $sistemaOperativo);
        $pts += $ficha['pts'];
        array_push($motivos, ...$ficha['motivos']);
        $forzarP1 = $forzarP1 || $ficha['forzarP1'];

        $prio = match (true) {
            $forzarP1 || $pts >= 10 => 'P1',
            $pts >= 7 => 'P2',
            $pts >= 4 => 'P3',
            $pts >= 1 => 'P4',
            default => 'OK',
        };

        return [
            'ant' => $ant,
            'band' => $band,
            'pts' => $pts,
            'prio' => $prio,
            'motivos' => $motivos === [] ? 'Cumple criterios' : implode('; ', $motivos),
            'f_hdd' => $ficha['f_hdd'],
            'f_ram' => $ficha['f_ram'],
            'f_disco' => $ficha['f_disco'],
            'f_so' => $ficha['f_so'],
            'home' => $ficha['home'],
            'socat' => $ficha['socat'],
            'rcat' => $ficha['rcat'],
            'dcap' => $ficha['dcap'],
            'dtipo' => $ficha['dtipo'],
        ];
    }

    /** @var array<string, array<string, mixed>> */
    private static array $cacheFicha = [];

    /**
     * Puntaje de la ficha técnica (RAM, disco, S.O.). Depende solo de textos
     * de catálogo que se repiten en miles de equipos, por eso se memoiza.
     *
     * @return array<string, mixed>
     */
    private static function evaluarFicha(?string $ram, ?string $almacenamiento, ?string $tipoDisco, ?string $sistemaOperativo): array
    {
        $clave = json_encode([$ram, $almacenamiento, $tipoDisco, $sistemaOperativo]);
        if (isset(self::$cacheFicha[$clave])) {
            return self::$cacheFicha[$clave];
        }

        $pts = 0;
        $motivos = [];
        $forzarP1 = false;

        // --- RAM ---
        $ramGb = self::primerNumeroGb($ram);
        $fRam = 0;
        if ($ramGb === null) {
            $rcat = 'Sin dato';
            $pts += 1;
            $motivos[] = 'RAM sin dato';
        } elseif ($ramGb < 8) {
            $rcat = '< 8 GB';
            $pts += 3;
            $fRam = 1;
            $motivos[] = 'RAM '.self::fmtGb($ramGb).' GB';
        } elseif ($ramGb < 16) {
            $rcat = '8 a < 16 GB';
            $pts += 2;
            $fRam = 1;
            $motivos[] = 'RAM '.self::fmtGb($ramGb).' GB';
        } else {
            $rcat = '≥ 16 GB';
        }

        // --- Disco: capacidad y tipo ---
        $discoGb = self::mayorCapacidadGb($almacenamiento);
        $fDisco = 0;
        if ($discoGb === null) {
            $dcap = 'Sin dato';
            $pts += 1;
            $motivos[] = 'Disco sin dato';
        } elseif ($discoGb < 512) {
            $dcap = '< 512 GB';
            $pts += 2;
            $fDisco = 1;
            $motivos[] = 'Disco '.self::fmtGb($discoGb).' GB';
        } else {
            $dcap = '≥ 512 GB';
        }

        $tipoNorm = Str::lower(Str::ascii((string) $tipoDisco));
        $fHdd = 0;
        if ($tipoNorm === '') {
            $dtipo = 'Sin dato';
        } elseif (preg_match('/ssd|nvme/', $tipoNorm)) {
            $dtipo = 'SSD';
        } else {
            $dtipo = 'HDD';
            $pts += 2;
            $fHdd = 1;
            $motivos[] = 'Disco HDD';
        }

        // --- Sistema operativo ---
        $so = self::clasificarSo($sistemaOperativo);
        $fSo = 0;
        if ($so['socat'] === 'Otro/Sin dato' && self::vacio($sistemaOperativo)) {
            $pts += 1;
            $motivos[] = 'S.O. sin dato';
        } elseif (in_array($so['socat'], ['Windows 7', 'Windows 8'], true)) {
            $pts += 5;
            $fSo = 1;
            $forzarP1 = true;
            $motivos[] = $so['socat'].' (sin soporte)';
        } elseif ($so['socat'] === 'Windows 10') {
            $pts += 3;
            $fSo = 1;
            $motivos[] = 'Windows 10';
        } elseif ($so['socat'] === 'Windows 11 Home') {
            $pts += 3;
            $motivos[] = 'Windows 11 Home';
        }

        return self::$cacheFicha[$clave] = [
            'pts' => $pts, 'motivos' => $motivos, 'forzarP1' => $forzarP1,
            'f_hdd' => $fHdd, 'f_ram' => $fRam, 'f_disco' => $fDisco, 'f_so' => $fSo,
            'home' => $so['home'], 'socat' => $so['socat'],
            'rcat' => $rcat, 'dcap' => $dcap, 'dtipo' => $dtipo,
        ];
    }

    /**
     * @return array{socat: string, home: bool}
     */
    public static function clasificarSo(?string $nombre): array
    {
        $t = Str::lower(Str::ascii((string) $nombre));

        if (self::vacio($nombre)) {
            return ['socat' => 'Otro/Sin dato', 'home' => false];
        }

        $home = (bool) preg_match('/\bhome\b/', $t);

        // Acepta "Windows 11 Pro", "Win 10", "W11", "Windows 11 Home Single Language"...
        $ver = preg_match('/\b(?:windows|win|w)\s*-?\s*(xp|vista|7|8(?:\.1)?|10|11)\b/', $t, $m) ? $m[1] : null;

        return match (true) {
            in_array($ver, ['xp', 'vista', '7'], true) => ['socat' => 'Windows 7', 'home' => $home],
            $ver !== null && str_starts_with($ver, '8') => ['socat' => 'Windows 8', 'home' => $home],
            $ver === '10' => ['socat' => 'Windows 10', 'home' => $home],
            $ver === '11' => ['socat' => $home ? 'Windows 11 Home' : 'Windows 11', 'home' => $home],
            (bool) preg_match('/mac|\bios\b/', $t) => ['socat' => 'macOS/iOS', 'home' => false],
            default => ['socat' => 'Otro/Sin dato', 'home' => false],
        };
    }

    /** Nombre corto del S.O. para mostrar ("Windows 11 Home" → "Windows 11"). */
    public static function nombreSoCorto(string $socat, ?string $original): string
    {
        return match ($socat) {
            'Windows 11 Home' => 'Windows 11',
            'Otro/Sin dato' => self::vacio($original) ? 'Sin dato' : (string) $original,
            default => $socat,
        };
    }

    private static function vacio(?string $v): bool
    {
        $t = Str::lower(trim((string) $v));

        return $t === '' || in_array($t, ['n/a', 'na', 'no aplica', 'por validar', 'pendiente', '-'], true);
    }

    private static function primerNumeroGb(?string $texto): ?float
    {
        if (self::vacio($texto)) {
            return null;
        }

        $gb = self::capacidadesGb($texto);

        return $gb === [] ? null : $gb[0];
    }

    private static function mayorCapacidadGb(?string $texto): ?float
    {
        if (self::vacio($texto)) {
            return null;
        }

        $gb = self::capacidadesGb($texto);

        return $gb === [] ? null : max($gb);
    }

    /**
     * Extrae las capacidades de un texto como "256 Gb SSD | 1 TB" → [256.0, 1024.0].
     * Sin unidad se asume GB (el catálogo viene como "8.00 Gb", "512 Gb").
     *
     * @return list<float>
     */
    private static function capacidadesGb(string $texto): array
    {
        preg_match_all('/(\d+(?:[.,]\d+)?)\s*(tb|gb|g|t)?/i', $texto, $m, PREG_SET_ORDER);

        $out = [];
        foreach ($m as $hit) {
            $n = (float) str_replace(',', '.', $hit[1]);
            $unidad = Str::lower($hit[2] ?? '');
            $out[] = in_array($unidad, ['tb', 't'], true) ? $n * 1024 : $n;
        }

        return $out;
    }

    private static function fmtGb(float $gb): string
    {
        return rtrim(rtrim(number_format($gb, 2, '.', ''), '0'), '.');
    }
}
