<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Procesador, RAM, Almacenamiento y Sistema Operativo del activo dejan de
 * guardarse como texto dentro de `assets.especificaciones` (JSON) y pasan a ser
 * FKs reales a sus catálogos. Así, fusionar/renombrar un valor del catálogo
 * repunta/actualiza todos los activos, igual que Marca/Modelo/Propiedad.
 *
 * `up()` crea las columnas, convierte el texto existente (reutiliza el registro
 * del catálogo con el mismo nombre —sin distinguir mayúsculas ni espacios
 * sobrantes— o lo crea) y quita esas claves del JSON. `down()` hace el camino
 * inverso (devuelve el texto al JSON) para que sea reversible sin perder datos.
 * `generacion`, hostname, MACs y demás siguen viviendo en el JSON.
 */
return new class extends Migration
{
    /** columna FK => [tabla del catálogo, claves del JSON que alimentan esa FK] */
    private const SPECS = [
        'procesador_id' => ['procesadores', ['procesador']],
        'ram_id' => ['rams', ['ram']],
        'almacenamiento_id' => ['almacenamientos', ['disco_duro', 'almacenamiento']],
        'sistema_operativo_id' => ['sistemas_operativos', ['sistema_operativo']],
    ];

    public function up(): void
    {
        Schema::table('assets', function (Blueprint $table) {
            foreach (self::SPECS as $columna => [$catalogo]) {
                $table->foreignId($columna)->nullable()->after('modelo_id')
                    ->constrained($catalogo)->nullOnDelete();
            }
        });

        $this->moverTextoAFks();
    }

    public function down(): void
    {
        $this->devolverFksATexto();

        Schema::table('assets', function (Blueprint $table) {
            foreach (array_keys(self::SPECS) as $columna) {
                $table->dropConstrainedForeignId($columna);
            }
        });
    }

    private function moverTextoAFks(): void
    {
        $catalogos = [];

        foreach (self::SPECS as $columna => [$tabla]) {
            $catalogos[$columna] = DB::table($tabla)->get(['id', 'nombre'])
                ->mapWithKeys(fn ($f) => [$this->clave($f->nombre) => $f->id])
                ->all();
        }

        DB::table('assets')->whereNotNull('especificaciones')->orderBy('id')
            ->chunkById(500, function ($assets) use (&$catalogos) {
                foreach ($assets as $asset) {
                    $json = json_decode($asset->especificaciones, true);

                    if (! is_array($json)) {
                        continue;
                    }

                    $cambios = [];

                    foreach (self::SPECS as $columna => [$tabla, $claves]) {
                        $texto = null;

                        foreach ($claves as $clave) {
                            $valor = trim((string) ($json[$clave] ?? ''));
                            $texto ??= $valor !== '' ? $valor : null;
                            unset($json[$clave]);
                        }

                        if ($texto === null) {
                            continue;
                        }

                        $k = $this->clave($texto);

                        $catalogos[$columna][$k] ??= DB::table($tabla)->insertGetId([
                            'nombre' => $texto,
                            'activo' => true,
                            'created_at' => now(),
                            'updated_at' => now(),
                        ]);

                        $cambios[$columna] = $catalogos[$columna][$k];
                    }

                    $cambios['especificaciones'] = $json === [] ? null : json_encode($json, JSON_UNESCAPED_UNICODE);

                    DB::table('assets')->where('id', $asset->id)->update($cambios);
                }
            });
    }

    private function devolverFksATexto(): void
    {
        $nombres = [];

        foreach (self::SPECS as $columna => [$tabla]) {
            $nombres[$columna] = DB::table($tabla)->pluck('nombre', 'id')->all();
        }

        DB::table('assets')->orderBy('id')->chunkById(500, function ($assets) use ($nombres) {
            foreach ($assets as $asset) {
                $json = json_decode($asset->especificaciones ?? 'null', true);
                $json = is_array($json) ? $json : [];

                foreach (self::SPECS as $columna => [, $claves]) {
                    $id = $asset->{$columna};

                    if ($id !== null && isset($nombres[$columna][$id])) {
                        $json[$claves[0]] = $nombres[$columna][$id];
                    }
                }

                DB::table('assets')->where('id', $asset->id)->update([
                    'especificaciones' => $json === [] ? null : json_encode($json, JSON_UNESCAPED_UNICODE),
                ]);
            }
        });
    }

    private function clave(?string $nombre): string
    {
        return mb_strtolower(preg_replace('/\s+/u', ' ', trim((string) $nombre)));
    }
};
