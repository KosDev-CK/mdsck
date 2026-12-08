<?php

namespace Modules\GestionTI\Tests\Feature\Catalogos;

use App\Models\Screen;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Modules\GestionTI\Livewire\Catalogos\Inventario;
use Modules\GestionTI\Models\ArticuloSolicitud;
use Modules\GestionTI\Models\Almacenamiento;
use Modules\GestionTI\Models\AssetAssignment;
use Modules\GestionTI\Models\CentroCosto;
use Modules\GestionTI\Models\Empleado;
use Modules\GestionTI\Models\Empresa;
use Modules\GestionTI\Models\Proveedor;
use Modules\GestionTI\Models\Ram;
use Modules\GestionTI\Models\Recepcion;
use Modules\GestionTI\Models\SistemaOperativo;
use Modules\GestionTI\Models\SolicitudProveedor;
use Modules\GestionTI\Models\SolicitudSicBorrador;
use Modules\GestionTI\Models\Ticket;
use Modules\GestionTI\Models\TipoAviso;
use Modules\GestionTI\Models\TipoAvisoDestinatario;
use Modules\GestionTI\Models\Validador;
use Modules\GestionTI\Models\Asset;
use Modules\GestionTI\Models\EstatusActivo;
use Modules\GestionTI\Models\PeriodicidadMantenimiento;
use Modules\GestionTI\Models\Procesador;
use Modules\GestionTI\Models\StockMinimo;
use Modules\GestionTI\Models\TipoEquipo;
use Modules\GestionTI\Models\Ubicacion;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class InventarioMergeTest extends TestCase
{
    use RefreshDatabase;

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

    public function test_merge_button_appears_only_for_tabs_with_merge_references_configured(): void
    {
        $this->actingAs($this->actingUser());

        // No se usa assertDontSee('Fusionar duplicados') a secas: la modal
        // de ayuda ("?", ver AyudaCatalog::contenido('catalogos-inventario'))
        // explica el concepto "Fusionar duplicados" de forma genérica para
        // toda la pantalla, sin importar la pestaña activa — no es un bug,
        // es documentación (mismo criterio ya aplicado en DashboardTest). Se
        // verifica en su lugar la ausencia del botón real, único por tener
        // el atributo wire:click="openMerge" (la modal de ayuda es texto
        // estático, sin ese atributo).
        Livewire::test(Inventario::class)
            ->assertSee('Fusionar duplicados')
            ->call('setTab', 'periodicidad_mantenimiento')
            ->assertDontSee('wire:click="openMerge"', false)
            ->call('setTab', 'stock_minimo')
            ->assertDontSee('wire:click="openMerge"', false);
    }

    public function test_merging_two_tipo_equipo_reassigns_every_reference_and_deletes_the_duplicate(): void
    {
        $this->actingAs($this->actingUser());

        $duplicate = TipoEquipo::create(['nombre' => 'MONITOR']);
        $keep = TipoEquipo::create(['nombre' => 'Monitor']);
        $estatus = EstatusActivo::create(['codigo' => 'en_stock', 'nombre' => 'En stock']);
        $ubicacion = Ubicacion::create(['nombre' => 'Guanajuato']);

        $articulo = ArticuloSolicitud::create([
            'codigo' => 'ART-100',
            'descripcion' => 'Monitor genérico',
            'unidad_medida' => 'pieza',
            'tipo_equipo_id' => $duplicate->id,
        ]);

        $periodicidad = PeriodicidadMantenimiento::create([
            'tipo_equipo_id' => $duplicate->id,
            'meses_sugeridos' => 12,
        ]);

        $stock = StockMinimo::create([
            'tipo_equipo_id' => $duplicate->id,
            'ubicacion_id' => $ubicacion->id,
            'cantidad_minima' => 3,
        ]);

        $asset = Asset::create([
            'codigo' => 'KOS-MONITOR-000001',
            'tipo_equipo_id' => $duplicate->id,
            'origen_tipo' => 'ajuste_manual',
            'estatus_id' => $estatus->id,
        ]);

        Livewire::test(Inventario::class)
            ->call('openMerge')
            ->set('mergeDeleteIds', [$duplicate->id])
            ->set('mergeKeepId', $keep->id)
            ->call('confirmMerge')
            ->assertHasNoErrors();

        $this->assertDatabaseMissing('tipos_equipo', ['id' => $duplicate->id]);
        $this->assertDatabaseHas('tipos_equipo', ['id' => $keep->id]);

        $this->assertSame($keep->id, $articulo->fresh()->tipo_equipo_id);
        $this->assertSame($keep->id, $periodicidad->fresh()->tipo_equipo_id);
        $this->assertSame($keep->id, $stock->fresh()->tipo_equipo_id);
        $this->assertSame($keep->id, $asset->fresh()->tipo_equipo_id);
    }

    public function test_merging_two_procesadores_reassigns_the_articulo_and_deletes_the_duplicate(): void
    {
        $this->actingAs($this->actingUser());

        $duplicate = Procesador::create(['nombre' => 'core i7']);
        $keep = Procesador::create(['nombre' => 'Core i7']);

        $articulo = ArticuloSolicitud::create([
            'codigo' => 'ART-PROC-100',
            'descripcion' => 'Laptop genérica',
            'unidad_medida' => 'pieza',
            'procesador_id' => $duplicate->id,
        ]);

        Livewire::test(Inventario::class)
            ->call('setTab', 'procesadores')
            ->call('openMerge')
            ->set('mergeDeleteIds', [$duplicate->id])
            ->set('mergeKeepId', $keep->id)
            ->call('confirmMerge')
            ->assertHasNoErrors();

        $this->assertDatabaseMissing('procesadores', ['id' => $duplicate->id]);
        $this->assertDatabaseHas('procesadores', ['id' => $keep->id]);
        $this->assertSame($keep->id, $articulo->fresh()->procesador_id);
    }

    private function nuevoAsset(array $extra = []): Asset
    {
        $tipo = TipoEquipo::firstOrCreate(['nombre' => 'Laptop']);
        $estatus = EstatusActivo::firstOrCreate(['codigo' => 'en_stock'], ['nombre' => 'En stock']);

        return Asset::create($extra + [
            'codigo' => 'KOS-LAPTOP-'.str_pad((string) (Asset::count() + 1), 6, '0', STR_PAD_LEFT),
            'tipo_equipo_id' => $tipo->id,
            'origen_tipo' => 'migracion_historica',
            'estatus_id' => $estatus->id,
        ]);
    }

    private function fusionar(string $tab, int $duplicadoId, int $conservarId): void
    {
        Livewire::test(Inventario::class)
            ->call('setTab', $tab)
            ->call('openMerge')
            ->set('mergeDeleteIds', [$duplicadoId])
            ->set('mergeKeepId', $conservarId)
            ->call('confirmMerge')
            ->assertHasNoErrors();
    }

    public function test_merging_procesadores_rams_and_almacenamientos_reassigns_the_assets(): void
    {
        $this->actingAs($this->actingUser());

        foreach ([
            ['procesadores', Procesador::class, 'procesador_id'],
            ['rams', Ram::class, 'ram_id'],
            ['almacenamientos', Almacenamiento::class, 'almacenamiento_id'],
        ] as [$tab, $modelo, $columna]) {
            $duplicado = $modelo::create(['nombre' => 'valor duplicado']);
            $conservar = $modelo::create(['nombre' => 'Valor']);
            $asset = $this->nuevoAsset([$columna => $duplicado->id]);

            $this->fusionar($tab, $duplicado->id, $conservar->id);

            $this->assertSame($conservar->id, $asset->fresh()->{$columna}, "Fusionar {$tab} no repuntó el activo");
            $this->assertNull($modelo::find($duplicado->id));
        }
    }

    public function test_merging_sistemas_operativos_reassigns_assets_and_assignments(): void
    {
        $this->actingAs($this->actingUser());

        $duplicado = SistemaOperativo::create(['nombre' => 'win 11']);
        $conservar = SistemaOperativo::create(['nombre' => 'Windows 11']);
        $asset = $this->nuevoAsset(['sistema_operativo_id' => $duplicado->id]);
        $empleado = Empleado::create(['numero_empleado' => '100', 'nombre' => 'Empleado de Prueba']);
        $asignacion = AssetAssignment::create([
            'asset_id' => $asset->id,
            'empleado_id' => $empleado->id,
            'fecha_asignacion' => '2026-02-01',
            'estado_equipo_entrega' => 'nuevo',
            'sistema_operativo_id' => $duplicado->id,
        ]);

        $this->fusionar('sistemas_operativos', $duplicado->id, $conservar->id);

        $this->assertSame($conservar->id, $asset->fresh()->sistema_operativo_id);
        $this->assertSame($conservar->id, $asignacion->fresh()->sistema_operativo_id);
        $this->assertNull(SistemaOperativo::find($duplicado->id));
    }

    public function test_deleting_a_catalog_value_used_by_an_asset_is_rejected(): void
    {
        $this->actingAs($this->actingUser());

        $ram = Ram::create(['nombre' => '16GB']);
        $asset = $this->nuevoAsset(['ram_id' => $ram->id]);

        Livewire::test(Inventario::class)
            ->call('setTab', 'rams')
            ->call('delete', $ram->id);

        $this->assertNotNull(Ram::find($ram->id));
        $this->assertSame($ram->id, $asset->fresh()->ram_id);
    }

    public function test_merging_tipo_equipo_also_reassigns_the_solicitud_sic_borradores(): void
    {
        $this->actingAs($this->actingUser());

        $duplicado = TipoEquipo::create(['nombre' => 'Lap']);
        $conservar = TipoEquipo::create(['nombre' => 'Laptop']);
        $empleado = Empleado::create(['numero_empleado' => '200', 'nombre' => 'Solicitante']);
        $ticket = Ticket::create(['fecha' => '2026-08-01', 'empleado_id' => $empleado->id, 'sdp_display_id' => 'SDP-MERGE']);
        $empresa = Empresa::create(['razon_social' => 'Empresa Merge', 'nombre_comercial' => 'Empresa Merge']);
        $centro = CentroCosto::create(['codigo' => 'CC-MERGE', 'nombre' => 'Corporativo', 'empresa_id' => $empresa->id]);
        $borrador = SolicitudSicBorrador::create([
            'ticket_id' => $ticket->id,
            'empleado_id' => $empleado->id,
            'tipo_equipo_id' => $duplicado->id,
            'motivo' => 'Equipo nuevo',
            'centro_costo_id' => $centro->id,
            'urgencia' => 'media',
            'fecha_solicitud' => '2026-08-01',
            'folio_sic' => 'SIC-MERGE',
        ]);

        $this->fusionar('tipo_equipo', $duplicado->id, $conservar->id);

        $this->assertSame($conservar->id, $borrador->fresh()->tipo_equipo_id);
        $this->assertNull(TipoEquipo::find($duplicado->id));
    }

    public function test_merging_validadores_also_reassigns_recepciones_and_aviso_destinatarios(): void
    {
        $this->actingAs($this->actingUser());

        $duplicado = Validador::create(['nombre' => 'jperez']);
        $conservar = Validador::create(['nombre' => 'Juan Pérez']);
        $proveedor = Proveedor::create(['razon_social' => 'Proveedor Merge', 'nombre_comercial' => 'Proveedor Merge']);
        $solicitud = SolicitudProveedor::create([
            'folio' => 'SP-MERGE',
            'vendor_id' => $proveedor->id,
            'fecha_solicitud' => '2026-08-01',
            'tipo_solicitud' => 'regular',
        ]);
        $recepcion = Recepcion::create([
            'solicitud_proveedor_id' => $solicitud->id,
            'folio_remision' => 'REM-MERGE',
            'fecha_recepcion' => '2026-08-05',
            'recibido_por_id' => $duplicado->id,
            'ubicacion_id' => Ubicacion::create(['nombre' => 'Almacén Merge'])->id,
        ]);
        $aviso = TipoAviso::create([
            'codigo' => 'merge_test',
            'descripcion' => 'Aviso de prueba',
            'entidad_relacionada' => 'asset',
            'evento_disparador' => 'creado',
            'plantilla_mensaje' => 'Hola',
            'activo' => true,
        ]);
        $destinatario = TipoAvisoDestinatario::create([
            'tipo_aviso_id' => $aviso->id,
            'tipo_destinatario' => 'validador',
            'validador_id' => $duplicado->id,
        ]);

        $this->fusionar('validadores', $duplicado->id, $conservar->id);

        $this->assertSame($conservar->id, $recepcion->fresh()->recibido_por_id);
        $this->assertSame($conservar->id, $destinatario->fresh()->validador_id);
        $this->assertNull(Validador::find($duplicado->id));
    }

    public function test_can_merge_several_duplicates_into_a_single_record_at_once(): void
    {
        $this->actingAs($this->actingUser());

        $keep = Ram::create(['nombre' => '16.00 Gb']);
        $dup1 = Ram::create(['nombre' => '16 Gb']);
        $dup2 = Ram::create(['nombre' => '16.0 Gb']);
        $dup3 = Ram::create(['nombre' => '16.00GB']);
        $otro = Ram::create(['nombre' => '8.00 Gb']);

        $a1 = $this->nuevoAsset(['ram_id' => $dup1->id]);
        $a2 = $this->nuevoAsset(['ram_id' => $dup2->id]);
        $a3 = $this->nuevoAsset(['ram_id' => $dup3->id]);
        $aKeep = $this->nuevoAsset(['ram_id' => $keep->id]);
        $aOtro = $this->nuevoAsset(['ram_id' => $otro->id]);

        Livewire::test(Inventario::class)
            ->call('setTab', 'rams')
            ->call('openMerge')
            ->set('mergeDeleteIds', [$dup1->id, $dup2->id, $dup3->id])
            ->set('mergeKeepId', $keep->id)
            ->call('confirmMerge')
            ->assertHasNoErrors()
            ->assertSet('showMergeModal', false)
            ->assertSet('mergeDeleteIds', []);

        foreach ([$a1, $a2, $a3, $aKeep] as $asset) {
            $this->assertSame($keep->id, $asset->fresh()->ram_id);
        }

        $this->assertSame($otro->id, $aOtro->fresh()->ram_id, 'Un registro no marcado no debe tocarse.');
        $this->assertNull(Ram::find($dup1->id));
        $this->assertNull(Ram::find($dup2->id));
        $this->assertNull(Ram::find($dup3->id));
        $this->assertNotNull(Ram::find($keep->id));
        $this->assertNotNull(Ram::find($otro->id));
    }

    public function test_choosing_the_record_to_keep_unchecks_it_from_the_records_to_delete(): void
    {
        $this->actingAs($this->actingUser());

        $a = Ram::create(['nombre' => '8 Gb']);
        $b = Ram::create(['nombre' => '8.00 Gb']);
        $c = Ram::create(['nombre' => '8 GB']);

        Livewire::test(Inventario::class)
            ->call('setTab', 'rams')
            ->call('openMerge')
            ->set('mergeDeleteIds', [$a->id, $b->id, $c->id])
            ->set('mergeKeepId', $b->id)
            ->assertSet('mergeDeleteIds', [$a->id, $c->id]);
    }

    public function test_select_all_visible_marks_them_except_the_one_to_keep(): void
    {
        $this->actingAs($this->actingUser());

        $a = Ram::create(['nombre' => '4 Gb']);
        $b = Ram::create(['nombre' => '4.00 Gb']);
        $c = Ram::create(['nombre' => '4 GB']);

        Livewire::test(Inventario::class)
            ->call('setTab', 'rams')
            ->call('openMerge')
            ->set('mergeKeepId', $b->id)
            ->call('selectAllVisibleForMerge', [$a->id, $b->id, $c->id])
            ->assertSet('mergeDeleteIds', [$a->id, $c->id])
            ->call('clearMergeSelection')
            ->assertSet('mergeDeleteIds', []);
    }

    public function test_merge_requires_at_least_one_record_to_delete_and_one_to_keep(): void
    {
        $this->actingAs($this->actingUser());

        $a = Ram::create(['nombre' => '4 Gb']);

        Livewire::test(Inventario::class)
            ->call('setTab', 'rams')
            ->call('openMerge')
            ->set('mergeKeepId', $a->id)
            ->call('confirmMerge')
            ->assertHasErrors(['mergeDeleteIds']);

        Livewire::test(Inventario::class)
            ->call('setTab', 'rams')
            ->call('openMerge')
            ->set('mergeDeleteIds', [$a->id])
            ->call('confirmMerge')
            ->assertHasErrors(['mergeKeepId']);

        $this->assertNotNull(Ram::find($a->id));
    }

    public function test_a_failed_multi_merge_changes_nothing(): void
    {
        $this->actingAs($this->actingUser());

        $keep = Ram::create(['nombre' => '16.00 Gb']);
        $dup = Ram::create(['nombre' => '16 Gb']);
        $asset = $this->nuevoAsset(['ram_id' => $dup->id]);

        // Un id inexistente entre los marcados invalida toda la fusión.
        Livewire::test(Inventario::class)
            ->call('setTab', 'rams')
            ->call('openMerge')
            ->set('mergeDeleteIds', [$dup->id, 999999])
            ->set('mergeKeepId', $keep->id)
            ->call('confirmMerge')
            ->assertHasErrors();

        $this->assertSame($dup->id, $asset->fresh()->ram_id);
        $this->assertNotNull(Ram::find($dup->id));
    }

    public function test_the_merge_modal_lists_every_record_with_delete_and_keep_controls(): void
    {
        $this->actingAs($this->actingUser());

        Ram::create(['nombre' => '16.00 Gb']);
        Ram::create(['nombre' => '16 Gb']);

        Livewire::test(Inventario::class)
            ->call('setTab', 'rams')
            ->call('openMerge')
            ->assertSee('todos los duplicados')
            ->assertSee('16.00 Gb')
            ->assertSee('16 Gb')
            ->assertSee('Marcar los visibles');
    }


    public function test_merging_a_record_into_itself_is_rejected(): void
    {
        $this->actingAs($this->actingUser());

        $tipoEquipo = TipoEquipo::create(['nombre' => 'Laptop']);

        Livewire::test(Inventario::class)
            ->call('openMerge')
            ->set('mergeKeepId', $tipoEquipo->id)
            ->set('mergeDeleteIds', [$tipoEquipo->id])
            ->call('confirmMerge')
            ->assertHasErrors(['mergeDeleteIds.0']);

        $this->assertDatabaseHas('tipos_equipo', ['id' => $tipoEquipo->id]);
    }
}
