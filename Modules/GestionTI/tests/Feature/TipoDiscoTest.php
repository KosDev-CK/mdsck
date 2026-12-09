<?php

namespace Modules\GestionTI\Tests\Feature;

use App\Models\Screen;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Livewire\Livewire;
use Modules\GestionTI\Livewire\Catalogos\Inventario;
use Modules\GestionTI\Models\Almacenamiento;
use Modules\GestionTI\Models\ArticuloSolicitud;
use Modules\GestionTI\Models\Asset;
use Modules\GestionTI\Models\EstatusActivo;
use Modules\GestionTI\Models\Procesador;
use Modules\GestionTI\Models\Ram;
use Modules\GestionTI\Models\SistemaOperativo;
use Modules\GestionTI\Models\TipoDisco;
use Modules\GestionTI\Models\TipoEquipo;
use Modules\GestionTI\Support\EspecificacionVacia;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * Catálogo "Tipo de Disco" y la limpieza de rellenos ("N/A", "No aplica"...) en
 * procesador / RAM / almacenamiento / sistema operativo.
 */
class TipoDiscoTest extends TestCase
{
    use RefreshDatabase;

    private function nuevoAsset(array $extra = []): int
    {
        $tipo = TipoEquipo::firstOrCreate(['nombre' => 'Laptop']);
        $estatus = EstatusActivo::firstOrCreate(['codigo' => 'en_stock'], ['nombre' => 'En stock']);

        return DB::table('assets')->insertGetId($extra + [
            'codigo' => 'KOS-LAPTOP-'.str_pad((string) (DB::table('assets')->count() + 1), 6, '0', STR_PAD_LEFT),
            'tipo_equipo_id' => $tipo->id,
            'origen_tipo' => 'migracion_historica',
            'estatus_id' => $estatus->id,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function migracion(string $archivo): object
    {
        return require base_path("Modules/GestionTI/database/migrations/{$archivo}.php");
    }

    private function actingUser(): User
    {
        $screen = Screen::create([
            'module' => 'GestionTI',
            'group_label' => 'Inventarios',
            'name' => 'Catálogos de Inventario',
            'slug' => 'gestionti-catalogos-inventario',
            'route_name' => 'gestionti.catalogos.inventario',
            'permission_name' => 'screens.gestionti-catalogos-inventario.manage',
            'icon' => 'archive-box',
            'order' => 30,
        ]);

        $role = Role::findOrCreate('Almacén/TI', 'web');
        $role->givePermissionTo($screen->permission_name);

        $user = User::factory()->create(['is_active' => true]);
        $user->assignRole($role);

        return $user;
    }

    public function test_the_catalog_ships_with_ssd_nvme_and_mecanico(): void
    {
        $this->assertEqualsCanonicalizing(
            ['SSD', 'NVMe', 'Mecánico (HDD)'],
            TipoDisco::pluck('nombre')->all()
        );
    }

    public function test_detectar_reads_the_type_from_the_capacity_text_and_never_guesses(): void
    {
        $this->assertSame('SSD', TipoDisco::detectar('256 Gb SSD'));
        $this->assertSame('SSD', TipoDisco::detectar('256GB ssd'));
        $this->assertSame('SSD', TipoDisco::detectar('256 Gb SSD | 1000 Gb'));
        $this->assertSame('NVMe', TipoDisco::detectar('512 NVMe'));
        $this->assertSame('NVMe', TipoDisco::detectar('512 GB M.2'));
        $this->assertSame('Mecánico (HDD)', TipoDisco::detectar('1 TB HDD'));
        $this->assertSame('Mecánico (HDD)', TipoDisco::detectar('500 Gb mecánico'));

        // Solo capacidad o sin dato: no se adivina.
        $this->assertNull(TipoDisco::detectar('500 Gb'));
        $this->assertNull(TipoDisco::detectar('1000 Gb'));
        $this->assertNull(TipoDisco::detectar('NA'));
        $this->assertNull(TipoDisco::detectar(''));
        $this->assertNull(TipoDisco::detectar(null));
    }

    public function test_especificacion_vacia_recognizes_the_placeholders_but_not_real_values(): void
    {
        foreach (['N/A', 'NA', 'n/a', 'No aplica', 'no aplica', 'NO APLICA', 'Por validar', 'Pendiente', 'N.A.', '  ', '-', 'S/D', 'Sin dato'] as $relleno) {
            $this->assertTrue(EspecificacionVacia::es($relleno), "«{$relleno}» debía considerarse vacío");
            $this->assertNull(EspecificacionVacia::limpiar($relleno));
        }

        foreach (['i5', '8 GB', '256 Gb SSD', 'W11', 'Mac OS', 'Windows 11 Pro'] as $real) {
            $this->assertFalse(EspecificacionVacia::es($real), "«{$real}» es un valor real");
            $this->assertSame($real, EspecificacionVacia::limpiar($real));
        }

        $this->assertNull(EspecificacionVacia::limpiar(null));
        $this->assertSame('i7', EspecificacionVacia::limpiar('  i7 '));
    }

    public function test_clave_catalogo_treats_equivalent_spellings_as_the_same_value(): void
    {
        $iguales = [
            ['16.00 Gb', '16 GB', '16Gb', '16.0 gb'],
            ['256 Gb SSD |500 Gb', '256 Gb SSD | 500 Gb', '256 Gb SSD| 500Gb'],
            ['W 11', 'W11', 'w11'],
            ['8.00GB', '8 GB'],
        ];

        foreach ($iguales as $grupo) {
            $claves = array_unique(array_map(fn ($t) => \Modules\GestionTI\Support\ClaveCatalogo::de($t), $grupo));
            $this->assertCount(1, $claves, 'Debían ser equivalentes: '.implode(' / ', $grupo));
        }

        // Valores distintos no se confunden.
        $this->assertNotSame(\Modules\GestionTI\Support\ClaveCatalogo::de('8 GB'), \Modules\GestionTI\Support\ClaveCatalogo::de('16 GB'));
        $this->assertNotSame(\Modules\GestionTI\Support\ClaveCatalogo::de('W8'), \Modules\GestionTI\Support\ClaveCatalogo::de('W8.1'));
        $this->assertNotSame(\Modules\GestionTI\Support\ClaveCatalogo::de('256 Gb SSD'), \Modules\GestionTI\Support\ClaveCatalogo::de('256 Gb'));
    }

    public function test_the_catalog_tab_lets_you_create_a_tipo_de_disco_and_merge_it(): void
    {
        $this->actingAs($this->actingUser());

        Livewire::test(Inventario::class)
            ->call('setTab', 'tipos_disco')
            ->call('create')
            ->set('form.nombre', 'Híbrido (SSHD)')
            ->call('save')
            ->assertHasNoErrors();

        $this->assertDatabaseHas('tipos_disco', ['nombre' => 'Híbrido (SSHD)']);

        $duplicado = TipoDisco::create(['nombre' => 'ssd']);
        $conservar = TipoDisco::where('nombre', 'SSD')->firstOrFail();
        $asset = $this->nuevoAsset(['tipo_disco_id' => $duplicado->id]);

        Livewire::test(Inventario::class)
            ->call('setTab', 'tipos_disco')
            ->call('openMerge')
            ->set('mergeDeleteIds', [$duplicado->id])
            ->set('mergeKeepId', $conservar->id)
            ->call('confirmMerge')
            ->assertHasNoErrors();

        $this->assertSame($conservar->id, Asset::find($asset)->tipo_disco_id);
        $this->assertNull(TipoDisco::find($duplicado->id));
    }

    public function test_deleting_a_tipo_de_disco_in_use_is_rejected(): void
    {
        $this->actingAs($this->actingUser());

        $ssd = TipoDisco::where('nombre', 'SSD')->firstOrFail();
        $this->nuevoAsset(['tipo_disco_id' => $ssd->id]);

        Livewire::test(Inventario::class)
            ->call('setTab', 'tipos_disco')
            ->call('delete', $ssd->id);

        $this->assertNotNull(TipoDisco::find($ssd->id));
    }

    public function test_migration_deduces_the_tipo_from_existing_almacenamientos_and_leaves_capacity_only_empty(): void
    {
        $migracion = $this->migracion('2026_12_08_000002_create_tipos_disco_table_and_asset_tipo_disco');
        $migracion->down();
        $this->assertFalse(Schema::hasTable('tipos_disco'));

        $ssd = Almacenamiento::create(['nombre' => '256 Gb SSD']);
        $nvme = Almacenamiento::create(['nombre' => '512 NVMe']);
        $mixto = Almacenamiento::create(['nombre' => '256 Gb SSD | 1000 Gb']);
        $soloCapacidad = Almacenamiento::create(['nombre' => '500 Gb']);

        $a = $this->nuevoAsset(['almacenamiento_id' => $ssd->id]);
        $b = $this->nuevoAsset(['almacenamiento_id' => $nvme->id]);
        $c = $this->nuevoAsset(['almacenamiento_id' => $mixto->id]);
        $d = $this->nuevoAsset(['almacenamiento_id' => $soloCapacidad->id]);
        $e = $this->nuevoAsset();

        $migracion->up();

        $tipo = fn (int $id) => DB::table('tipos_disco')->where('id', DB::table('assets')->where('id', $id)->value('tipo_disco_id'))->value('nombre');

        $this->assertSame('SSD', $tipo($a));
        $this->assertSame('NVMe', $tipo($b));
        $this->assertSame('SSD', $tipo($c));
        $this->assertNull(DB::table('assets')->find($d)->tipo_disco_id, '"500 Gb" no dice el tipo: se asigna al validar.');
        $this->assertNull(DB::table('assets')->find($e)->tipo_disco_id);
        $this->assertSame(3, DB::table('tipos_disco')->count());
    }

    public function test_cleanup_migration_empties_placeholder_values_and_removes_them_from_the_catalogs(): void
    {
        $procesadorNa = Procesador::create(['nombre' => 'N/A']);
        $procesadorOk = Procesador::create(['nombre' => 'i5']);
        $ramNa = Ram::create(['nombre' => 'Por validar']);
        $discoNa = Almacenamiento::create(['nombre' => 'no aplica']);
        $discoOk = Almacenamiento::create(['nombre' => '256 Gb SSD']);
        $soNa = SistemaOperativo::create(['nombre' => 'NA']);
        $soPendiente = SistemaOperativo::create(['nombre' => 'Pendiente']);
        $soOk = SistemaOperativo::create(['nombre' => 'W11']);

        $conRelleno = $this->nuevoAsset([
            'procesador_id' => $procesadorNa->id, 'ram_id' => $ramNa->id,
            'almacenamiento_id' => $discoNa->id, 'sistema_operativo_id' => $soNa->id,
        ]);
        $real = $this->nuevoAsset([
            'procesador_id' => $procesadorOk->id, 'almacenamiento_id' => $discoOk->id, 'sistema_operativo_id' => $soOk->id,
        ]);
        $articulo = ArticuloSolicitud::create([
            'codigo' => 'ART-NA', 'descripcion' => 'Laptop', 'unidad_medida' => 'pieza',
            'procesador_id' => $procesadorNa->id, 'ram_id' => $ramNa->id, 'almacenamiento_id' => $discoNa->id,
        ]);

        $this->migracion('2026_12_08_000003_clear_placeholder_spec_values')->up();

        $fila = DB::table('assets')->find($conRelleno);
        $this->assertNull($fila->procesador_id);
        $this->assertNull($fila->ram_id);
        $this->assertNull($fila->almacenamiento_id);
        $this->assertNull($fila->sistema_operativo_id);

        $articulo->refresh();
        $this->assertNull($articulo->procesador_id);
        $this->assertNull($articulo->ram_id);
        $this->assertNull($articulo->almacenamiento_id);

        // Los valores reales no se tocan.
        $fila = DB::table('assets')->find($real);
        $this->assertSame($procesadorOk->id, $fila->procesador_id);
        $this->assertSame($discoOk->id, $fila->almacenamiento_id);
        $this->assertSame($soOk->id, $fila->sistema_operativo_id);

        // Y los rellenos ya no son registros del catálogo.
        $this->assertNull(Procesador::find($procesadorNa->id));
        $this->assertNull(Ram::find($ramNa->id));
        $this->assertNull(Almacenamiento::find($discoNa->id));
        $this->assertNull(SistemaOperativo::find($soNa->id));
        $this->assertNull(SistemaOperativo::find($soPendiente->id));
        $this->assertNotNull(Procesador::find($procesadorOk->id));
        $this->assertNotNull(SistemaOperativo::find($soOk->id));
    }
}
