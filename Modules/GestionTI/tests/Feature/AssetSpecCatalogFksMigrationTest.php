<?php

namespace Modules\GestionTI\Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Modules\GestionTI\Models\Asset;
use Modules\GestionTI\Models\EstatusActivo;
use Modules\GestionTI\Models\Procesador;
use Modules\GestionTI\Models\TipoEquipo;
use Tests\TestCase;

/**
 * La migración que convierte procesador/RAM/almacenamiento/SO de texto dentro de
 * `assets.especificaciones` a FKs reales. Se corre `down()` para volver al
 * esquema anterior, se siembran activos con el texto viejo y se corre `up()`.
 */
class AssetSpecCatalogFksMigrationTest extends TestCase
{
    use RefreshDatabase;

    private function migracion(): object
    {
        return require base_path('Modules/GestionTI/database/migrations/2026_12_08_000001_add_spec_catalog_fks_to_assets_table.php');
    }

    private function assetConTexto(string $codigo, ?array $json): int
    {
        $tipo = TipoEquipo::firstOrCreate(['nombre' => 'Laptop']);
        $estatus = EstatusActivo::firstOrCreate(['codigo' => 'en_stock'], ['nombre' => 'En stock']);

        return DB::table('assets')->insertGetId([
            'codigo' => $codigo,
            'tipo_equipo_id' => $tipo->id,
            'origen_tipo' => 'migracion_historica',
            'estatus_id' => $estatus->id,
            'especificaciones' => $json === null ? null : json_encode($json),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    public function test_up_converts_the_text_in_the_json_into_catalog_fks_and_strips_those_keys(): void
    {
        $migracion = $this->migracion();
        $migracion->down();
        $this->assertFalse(Schema::hasColumn('assets', 'procesador_id'));

        // "core i7" ya existe con otra capitalización: debe reutilizarse, no duplicarse.
        $existente = Procesador::create(['nombre' => 'Core i7']);

        $a = $this->assetConTexto('KOS-LAPTOP-000001', [
            'procesador' => 'core  I7 ', 'ram' => '8 Gb', 'disco_duro' => '256 Gb SSD',
            'sistema_operativo' => 'W11', 'hostname' => 'HOST1', 'generacion' => '1135G7',
        ]);
        $b = $this->assetConTexto('KOS-LAPTOP-000002', [
            'procesador' => 'Core i7', 'ram' => '8 gb', 'almacenamiento' => '512 Gb SSD',
        ]);
        $sinSpecs = $this->assetConTexto('KOS-LAPTOP-000003', ['hostname' => 'HOST3']);
        $sinJson = $this->assetConTexto('KOS-LAPTOP-000004', null);

        $migracion->up();

        $fa = DB::table('assets')->find($a);
        $fb = DB::table('assets')->find($b);

        // Mismo valor (sin importar mayúsculas/espacios) => mismo registro de catálogo.
        $this->assertSame($existente->id, $fa->procesador_id);
        $this->assertSame($existente->id, $fb->procesador_id);
        $this->assertSame($fa->ram_id, $fb->ram_id);
        $this->assertSame(1, DB::table('procesadores')->count());
        $this->assertSame(1, DB::table('rams')->count());

        $this->assertSame('256 Gb SSD', DB::table('almacenamientos')->where('id', $fa->almacenamiento_id)->value('nombre'));
        $this->assertSame('512 Gb SSD', DB::table('almacenamientos')->where('id', $fb->almacenamiento_id)->value('nombre'));
        $this->assertSame('W11', DB::table('sistemas_operativos')->where('id', $fa->sistema_operativo_id)->value('nombre'));

        // Las claves migradas salen del JSON; el resto se conserva.
        $this->assertSame(['hostname' => 'HOST1', 'generacion' => '1135G7'], json_decode($fa->especificaciones, true));
        $this->assertNull($fb->especificaciones);

        $this->assertSame(['hostname' => 'HOST3'], json_decode(DB::table('assets')->find($sinSpecs)->especificaciones, true));
        $this->assertNull(DB::table('assets')->find($sinSpecs)->procesador_id);
        $this->assertNull(DB::table('assets')->find($sinJson)->especificaciones);
    }

    public function test_down_puts_the_catalog_names_back_into_the_json(): void
    {
        $asset = Asset::create([
            'codigo' => 'KOS-LAPTOP-000001',
            'tipo_equipo_id' => TipoEquipo::firstOrCreate(['nombre' => 'Laptop'])->id,
            'origen_tipo' => 'migracion_historica',
            'estatus_id' => EstatusActivo::firstOrCreate(['codigo' => 'en_stock'], ['nombre' => 'En stock'])->id,
            'procesador_id' => Procesador::create(['nombre' => 'i5'])->id,
            'especificaciones' => ['hostname' => 'HOST1'],
        ]);

        $this->migracion()->down();

        $this->assertFalse(Schema::hasColumn('assets', 'procesador_id'));
        $this->assertSame(
            ['hostname' => 'HOST1', 'procesador' => 'i5'],
            json_decode(DB::table('assets')->find($asset->id)->especificaciones, true)
        );
    }
}
