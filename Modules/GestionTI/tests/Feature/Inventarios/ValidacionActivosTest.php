<?php

namespace Modules\GestionTI\Tests\Feature\Inventarios;

use App\Models\Screen;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Modules\GestionTI\Livewire\Inventarios\ValidacionActivos;
use Modules\GestionTI\Models\Almacenamiento;
use Modules\GestionTI\Models\Asset;
use Modules\GestionTI\Models\AssetAssignment;
use Modules\GestionTI\Models\Empleado;
use Modules\GestionTI\Models\Empresa;
use Modules\GestionTI\Models\EstatusActivo;
use Modules\GestionTI\Models\Procesador;
use Modules\GestionTI\Models\Ram;
use Modules\GestionTI\Models\SistemaOperativo;
use Modules\GestionTI\Models\TipoDisco;
use Modules\GestionTI\Models\TipoEquipo;
use Modules\GestionTI\Models\Validador;
use Modules\GestionTI\Support\Ayuda\AyudaCatalog;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class ValidacionActivosTest extends TestCase
{
    use RefreshDatabase;

    private function actingUser(): User
    {
        $screen = Screen::create([
            'module' => 'GestionTI',
            'group_label' => 'Inventarios',
            'name' => 'Validación de Activos',
            'slug' => 'gestionti-validacion-activos',
            'route_name' => 'gestionti.validacion-activos.index',
            'permission_name' => 'screens.gestionti-validacion-activos.manage',
            'icon' => 'check-badge',
            'order' => 36,
        ]);

        $role = Role::findOrCreate('Almacén/TI', 'web');
        $role->givePermissionTo($screen->permission_name);

        $user = User::factory()->create(['is_active' => true, 'name' => 'Técnico de Prueba']);
        $user->assignRole($role);
        Validador::create(['nombre' => $user->name, 'user_id' => $user->id, 'activo' => true]);

        return $user;
    }

    /** Usuario validador al que además se le concedió "Puede quitar validación". */
    private function usuarioQueQuita(): User
    {
        $usuario = $this->actingUser();
        Validador::where('user_id', $usuario->id)->update(['puede_quitar_validacion' => true]);

        return $usuario;
    }

    /** Un usuario con permiso de pantalla pero que NO está dado de alta como validador. */
    private function usuarioSinValidador(): User
    {
        $usuario = $this->actingUser();
        Validador::where('user_id', $usuario->id)->delete();

        return $usuario;
    }

    private function asset(string $codigo, array $extra = [], string $tipo = 'Laptop'): Asset
    {
        return Asset::create($extra + [
            'codigo' => $codigo,
            'tipo_equipo_id' => TipoEquipo::firstOrCreate(['nombre' => $tipo])->id,
            'origen_tipo' => 'migracion_historica',
            'estatus_id' => EstatusActivo::firstOrCreate(['codigo' => 'en_stock'], ['nombre' => 'En stock'])->id,
        ]);
    }

    /** Un activo con los 5 datos completos. */
    private function completo(string $codigo, array $extra = []): Asset
    {
        return $this->asset($codigo, $extra + [
            'procesador_id' => Procesador::firstOrCreate(['nombre' => 'i5'])->id,
            'ram_id' => Ram::firstOrCreate(['nombre' => '8 GB'])->id,
            'almacenamiento_id' => Almacenamiento::firstOrCreate(['nombre' => '256 Gb SSD'])->id,
            'tipo_disco_id' => TipoDisco::where('nombre', 'SSD')->value('id'),
            'sistema_operativo_id' => SistemaOperativo::firstOrCreate(['nombre' => 'W11'])->id,
        ]);
    }

    private function codigosVisibles($componente): array
    {
        return $componente->viewData('records')->pluck('codigo')->all();
    }

    public function test_route_requires_the_screen_permission(): void
    {
        $this->actingAs(User::factory()->create(['is_active' => true]))
            ->get('/validacion-activos')->assertForbidden();

        $this->actingAs($this->actingUser())->get('/validacion-activos')->assertOk();
    }

    public function test_help_content_exists_for_the_screen(): void
    {
        $this->assertTrue(AyudaCatalog::existe('validacion-activos'));
        $this->assertArrayHasKey('proceso', AyudaCatalog::contenido('validacion-activos'));
    }

    public function test_lists_all_computo_assets_by_default_and_never_monitors(): void
    {
        $this->actingAs($this->actingUser());

        $this->asset('KOS-LAPTOP-000001'); // le falta todo
        $this->completo('KOS-LAPTOP-000002'); // completo
        $this->asset('KOS-MONITOR-000001', [], 'Monitor'); // no lleva ficha técnica

        // Por defecto se ven todos los equipos de cómputo (los monitores nunca).
        $componente = Livewire::test(ValidacionActivos::class)->assertSet('estadoFilter', 'todos');
        $this->assertEqualsCanonicalizing(['KOS-LAPTOP-000001', 'KOS-LAPTOP-000002'], $this->codigosVisibles($componente));

        // "Con datos pendientes" deja solo los incompletos.
        $componente->set('estadoFilter', 'pendientes');
        $this->assertSame(['KOS-LAPTOP-000001'], $this->codigosVisibles($componente));
    }

    public function test_summary_counts_pending_validated_and_missing_per_field(): void
    {
        $this->actingAs($this->actingUser());

        $this->asset('A-1'); // falta todo
        $this->asset('A-2', ['procesador_id' => Procesador::create(['nombre' => 'i7'])->id]); // faltan 4
        $this->completo('A-3', ['validacion_fisica_at' => now()]);
        $this->asset('M-1', [], 'Monitor');

        $resumen = Livewire::test(ValidacionActivos::class)->viewData('resumen');

        $this->assertSame(3, $resumen['total']);
        $this->assertSame(2, $resumen['pendientes']);
        $this->assertSame(1, $resumen['validados']);
        $this->assertSame(1, $resumen['faltas']['procesador_id']);
        $this->assertSame(2, $resumen['faltas']['ram_id']);
        $this->assertSame(2, $resumen['faltas']['tipo_disco_id']);
    }

    public function test_filters_by_estado_and_by_missing_field(): void
    {
        $this->actingAs($this->actingUser());

        $soloSinTipo = $this->completo('B-1', ['tipo_disco_id' => null]);
        $soloSinSo = $this->completo('B-2', ['sistema_operativo_id' => null]);
        $validado = $this->completo('B-3', ['validacion_fisica_at' => now()]);

        $c = Livewire::test(ValidacionActivos::class)->set('faltaFilter', 'tipo_disco_id');
        $this->assertSame(['B-1'], $this->codigosVisibles($c));

        $c->set('faltaFilter', 'sistema_operativo_id');
        $this->assertSame(['B-2'], $this->codigosVisibles($c));

        $c->set('faltaFilter', '')->set('estadoFilter', 'validados');
        $this->assertSame(['B-3'], $this->codigosVisibles($c));

        $c->set('estadoFilter', 'sin_validar');
        $this->assertEqualsCanonicalizing(['B-1', 'B-2'], $this->codigosVisibles($c));
    }

    public function test_search_by_serie_hostname_and_assigned_employee(): void
    {
        $this->actingAs($this->actingUser());

        $a = $this->asset('S-1', ['numero_serie' => 'SERIE-XYZ']);
        $b = $this->asset('S-2', ['especificaciones' => ['hostname' => 'HOST-ABC']]);
        $c = $this->asset('S-3');
        $empleado = Empleado::create(['numero_empleado' => '5001', 'nombre' => 'Laura Sánchez']);
        AssetAssignment::create(['asset_id' => $c->id, 'empleado_id' => $empleado->id, 'fecha_asignacion' => '2026-01-01', 'estado_equipo_entrega' => 'usado']);

        $componente = Livewire::test(ValidacionActivos::class);

        $this->assertSame(['S-1'], $this->codigosVisibles($componente->set('search', 'XYZ')));
        $this->assertSame(['S-2'], $this->codigosVisibles($componente->set('search', 'HOST-ABC')));
        $this->assertSame(['S-3'], $this->codigosVisibles($componente->set('search', 'Laura')));
        $this->assertSame(['S-3'], $this->codigosVisibles($componente->set('search', '5001')));
    }

    public function test_filters_by_empresa_of_the_assigned_employee(): void
    {
        $this->actingAs($this->actingUser());

        $empresa = Empresa::create(['razon_social' => 'Empresa Uno SA', 'nombre_comercial' => 'Empresa Uno']);
        $otra = Empresa::create(['razon_social' => 'Empresa Dos SA', 'nombre_comercial' => 'Empresa Dos']);
        $a = $this->asset('E-1');
        $b = $this->asset('E-2');

        foreach ([[$a, $empresa, '1'], [$b, $otra, '2']] as [$asset, $emp, $num]) {
            $empleado = Empleado::create(['numero_empleado' => $num, 'nombre' => "Emp {$num}", 'empresa_id' => $emp->id]);
            AssetAssignment::create(['asset_id' => $asset->id, 'empleado_id' => $empleado->id, 'fecha_asignacion' => '2026-01-01', 'estado_equipo_entrega' => 'usado']);
        }

        $c = Livewire::test(ValidacionActivos::class)->set('empresaFilter', (string) $empresa->id);
        $this->assertSame(['E-1'], $this->codigosVisibles($c));
    }

    public function test_save_updates_the_five_fields_and_marks_the_asset_as_validated_by_the_user(): void
    {
        $usuario = $this->actingUser();
        $this->actingAs($usuario);

        $asset = $this->asset('V-1');
        $procesador = Procesador::create(['nombre' => 'i7']);
        $ram = Ram::create(['nombre' => '16 GB']);
        $almacenamiento = Almacenamiento::create(['nombre' => '512 GB']);
        $nvme = TipoDisco::where('nombre', 'NVMe')->firstOrFail();
        $so = SistemaOperativo::create(['nombre' => 'W11']);

        Livewire::test(ValidacionActivos::class)
            ->call('openEdit', $asset->id)
            ->assertSet('showModal', true)
            ->assertSet('form.marcar_validado', true)
            ->set('form.procesador_id', $procesador->id)
            ->set('form.ram_id', $ram->id)
            ->set('form.almacenamiento_id', $almacenamiento->id)
            ->set('form.tipo_disco_id', $nvme->id)
            ->set('form.sistema_operativo_id', $so->id)
            ->call('save')
            ->assertHasNoErrors()
            ->assertSet('showModal', false);

        $asset->refresh();
        $this->assertSame($procesador->id, $asset->procesador_id);
        $this->assertSame($ram->id, $asset->ram_id);
        $this->assertSame($almacenamiento->id, $asset->almacenamiento_id);
        $this->assertSame($nvme->id, $asset->tipo_disco_id);
        $this->assertSame($so->id, $asset->sistema_operativo_id);
        $this->assertTrue($asset->estaValidadoFisicamente());
        $this->assertSame($usuario->id, $asset->validacion_fisica_por_user_id);
    }

    public function test_save_without_the_checkbox_stores_the_data_but_does_not_mark_it_validated(): void
    {
        $this->actingAs($this->actingUser());

        $asset = $this->asset('V-2');
        $ram = Ram::create(['nombre' => '16 GB']);

        Livewire::test(ValidacionActivos::class)
            ->call('openEdit', $asset->id)
            ->set('form.ram_id', $ram->id)
            ->set('form.marcar_validado', false)
            ->call('save')
            ->assertHasNoErrors();

        $asset->refresh();
        $this->assertSame($ram->id, $asset->ram_id);
        $this->assertFalse($asset->estaValidadoFisicamente());
        $this->assertNull($asset->validacion_fisica_por_user_id);
    }

    public function test_save_can_leave_a_field_empty_and_rejects_unknown_catalog_ids(): void
    {
        $this->actingAs($this->actingUser());

        $asset = $this->completo('V-3');

        Livewire::test(ValidacionActivos::class)
            ->call('openEdit', $asset->id)
            ->set('form.ram_id', '')
            ->call('save')
            ->assertHasNoErrors();

        $this->assertNull($asset->fresh()->ram_id);

        Livewire::test(ValidacionActivos::class)
            ->call('openEdit', $asset->id)
            ->set('form.procesador_id', 999999)
            ->call('save')
            ->assertHasErrors(['form.procesador_id']);
    }

    public function test_monitors_cannot_be_edited_from_this_screen(): void
    {
        $this->actingAs($this->actingUser());

        $monitor = $this->asset('M-9', [], 'Monitor');

        $this->expectException(\Illuminate\Database\Eloquent\ModelNotFoundException::class);
        Livewire::test(ValidacionActivos::class)->call('openEdit', $monitor->id);
    }

    public function test_quitar_validacion_returns_the_asset_to_sin_validar(): void
    {
        $this->actingAs($this->usuarioQueQuita());

        $asset = $this->completo('Q-1', ['validacion_fisica_at' => now(), 'validacion_fisica_por_user_id' => auth()->id()]);

        Livewire::test(ValidacionActivos::class)->call('quitarValidacion', $asset->id);

        $asset->refresh();
        $this->assertFalse($asset->estaValidadoFisicamente());
        $this->assertNull($asset->validacion_fisica_por_user_id);
    }

    public function test_bulk_tipo_disco_updates_unvalidated_assets_and_skips_validated_ones(): void
    {
        $this->actingAs($this->actingUser());

        $a = $this->asset('L-1');
        $b = $this->asset('L-2');
        $validado = $this->completo('L-3', ['validacion_fisica_at' => now()]);
        $mecanico = TipoDisco::where('nombre', 'Mecánico (HDD)')->firstOrFail();
        $tipoOriginal = $validado->tipo_disco_id;

        Livewire::test(ValidacionActivos::class)
            ->set('estadoFilter', 'todos')
            ->set('selected', [$a->id, $b->id, $validado->id])
            ->set('bulkTipoDiscoId', $mecanico->id)
            ->call('aplicarTipoDiscoLote')
            ->assertHasNoErrors()
            ->assertSet('selected', []);

        $this->assertSame($mecanico->id, $a->fresh()->tipo_disco_id);
        $this->assertSame($mecanico->id, $b->fresh()->tipo_disco_id);
        $this->assertFalse($a->fresh()->estaValidadoFisicamente(), 'La asignación en bloque no cuenta como validación.');
        $this->assertSame($tipoOriginal, $validado->fresh()->tipo_disco_id, 'Un activo validado no se toca.');
    }

    public function test_bulk_tipo_disco_requires_a_selection_and_a_type(): void
    {
        $this->actingAs($this->actingUser());

        $a = $this->asset('L-9');

        Livewire::test(ValidacionActivos::class)
            ->set('selected', [$a->id])
            ->call('aplicarTipoDiscoLote')
            ->assertHasErrors(['bulkTipoDiscoId']);

        Livewire::test(ValidacionActivos::class)
            ->set('bulkTipoDiscoId', TipoDisco::first()->id)
            ->call('aplicarTipoDiscoLote')
            ->assertHasErrors(['selected']);
    }

    public function test_toggle_select_page_marks_and_unmarks_the_given_ids(): void
    {
        $this->actingAs($this->actingUser());

        Livewire::test(ValidacionActivos::class)
            ->call('toggleSelectPage', [1, 2, 3])
            ->assertSet('selected', [1, 2, 3])
            ->call('toggleSelectPage', [1, 2, 3])
            ->assertSet('selected', []);
    }

    public function test_the_screen_renders_the_missing_markers_and_the_validation_badges(): void
    {
        $this->actingAs($this->actingUser());

        $this->asset('R-1');
        $this->completo('R-2', ['validacion_fisica_at' => now()]);

        Livewire::test(ValidacionActivos::class)
            ->set('estadoFilter', 'todos')
            ->assertSee('R-1')
            ->assertSee('Falta')
            ->assertSee('Sin validar')
            ->assertSee('Validado')
            ->assertSee('Validación de activos');
    }

    public function test_the_ficha_de_activo_shows_the_technical_sheet_and_the_validation(): void
    {
        $usuario = $this->actingUser();
        $this->actingAs($usuario);
        $screen = Screen::create([
            'module' => 'GestionTI', 'group_label' => 'Inventarios', 'name' => 'Ficha de Activo', 'slug' => 'gestionti-ficha-activo',
            'route_name' => 'gestionti.ficha-activo.index', 'permission_name' => 'screens.gestionti-ficha-activo.manage', 'icon' => 'clock', 'order' => 35,
        ]);
        $usuario->givePermissionTo($screen->permission_name);

        $asset = $this->completo('F-1', ['validacion_fisica_at' => now(), 'validacion_fisica_por_user_id' => $usuario->id, 'especificaciones' => ['hostname' => 'HOST-F1']]);

        $this->get(route('gestionti.ficha-activo.show', $asset->id))
            ->assertOk()
            ->assertSee('i5')
            ->assertSee('8 GB')
            ->assertSee('256 Gb SSD')
            ->assertSee('SSD')
            ->assertSee('W11')
            ->assertSee('HOST-F1')
            ->assertSee('Técnico de Prueba');
    }

    // ------------------------------------------------------------------ bitácora y "Validado por"

    public function test_a_validation_writes_the_log_with_the_user_and_the_changes_and_updates_fecha_and_validado_por(): void
    {
        $usuario = $this->actingUser();
        $this->actingAs($usuario);

        $asset = $this->completo('G-1');
        $ramAntes = $asset->ram->nombre;
        $nueva = Ram::create(['nombre' => '16 GB']);
        $nvme = TipoDisco::where('nombre', 'NVMe')->firstOrFail();

        Livewire::test(ValidacionActivos::class)
            ->call('openEdit', $asset->id)
            ->set('form.ram_id', $nueva->id)
            ->set('form.tipo_disco_id', $nvme->id)
            ->call('save')
            ->assertHasNoErrors();

        $validador = Validador::where('user_id', $usuario->id)->firstOrFail();
        $log = \Modules\GestionTI\Models\AssetValidationLog::where('asset_id', $asset->id)->firstOrFail();

        $this->assertSame($usuario->id, $log->user_id);
        $this->assertSame('Técnico de Prueba', $log->usuario_nombre);
        $this->assertSame($validador->id, $log->validador_id);
        $this->assertSame('validacion', $log->accion);
        $this->assertTrue($log->validacion_fisica);

        $this->assertCount(2, $log->cambios);
        $this->assertSame(['campo' => 'RAM', 'antes' => $ramAntes, 'despues' => '16 GB'], $log->cambios['ram_id']);
        $this->assertSame(['campo' => 'Tipo de disco', 'antes' => 'SSD', 'despues' => 'NVMe'], $log->cambios['tipo_disco_id']);

        // "Fecha de Validación" y "Validado por": el último que actualizó el activo.
        $compliance = \Modules\GestionTI\Models\AssetCompliance::where('asset_id', $asset->id)->firstOrFail();
        $this->assertSame(\App\Support\HoraLocal::hoy()->toDateString(), \Illuminate\Support\Carbon::parse($compliance->fecha_validacion)->toDateString());
        $this->assertSame($validador->id, $compliance->validado_por_id);
    }

    public function test_the_validador_of_the_logged_user_is_the_one_recorded_and_none_is_created(): void
    {
        $usuario = $this->actingUser();
        $this->actingAs($usuario);

        $existente = Validador::where('user_id', $usuario->id)->firstOrFail();
        $existente->update(['nombre' => 'NKSM', 'iniciales' => 'NKSM']);
        $asset = $this->asset('G-2');

        Livewire::test(ValidacionActivos::class)
            ->call('openEdit', $asset->id)
            ->set('form.ram_id', Ram::create(['nombre' => '8 GB'])->id)
            ->call('save');

        $this->assertSame(1, Validador::where('user_id', $usuario->id)->count());
        $this->assertSame(1, Validador::count(), 'No se crea ningún validador nuevo.');
        $this->assertSame($existente->id, \Modules\GestionTI\Models\AssetCompliance::where('asset_id', $asset->id)->value('validado_por_id'));
        $this->assertSame('NKSM', \Modules\GestionTI\Models\AssetValidationLog::where('asset_id', $asset->id)->value('validador_nombre'));
    }

    public function test_a_user_who_is_not_a_validador_cannot_validate_change_or_assign_anything(): void
    {
        $usuario = $this->usuarioSinValidador();
        $this->actingAs($usuario);

        $asset = $this->asset('X-1');
        $mecanico = TipoDisco::where('nombre', 'Mecánico (HDD)')->firstOrFail();
        $validadoAntes = $this->completo('X-2', ['validacion_fisica_at' => now()]);

        // Editar / guardar
        Livewire::test(ValidacionActivos::class)
            ->call('openEdit', $asset->id)
            ->assertSet('showModal', false);

        Livewire::test(ValidacionActivos::class)
            ->set('editingId', $asset->id)
            ->set('form', ['ram_id' => Ram::create(['nombre' => '16 GB'])->id, 'marcar_validado' => true])
            ->call('save');

        // Quitar validación
        Livewire::test(ValidacionActivos::class)->call('quitarValidacion', $validadoAntes->id);

        // Lote
        Livewire::test(ValidacionActivos::class)
            ->set('selected', [$asset->id])
            ->set('bulkTipoDiscoId', $mecanico->id)
            ->call('aplicarTipoDiscoLote');

        $this->assertNull($asset->fresh()->ram_id);
        $this->assertNull($asset->fresh()->tipo_disco_id);
        $this->assertTrue($validadoAntes->fresh()->estaValidadoFisicamente());
        $this->assertSame(0, \Modules\GestionTI\Models\AssetValidationLog::count());
        $this->assertSame(0, \Modules\GestionTI\Models\AssetCompliance::count());
        $this->assertSame(0, Validador::count(), 'No se crea un validador automáticamente.');
    }

    public function test_an_inactive_validador_cannot_validate_either(): void
    {
        $usuario = $this->actingUser();
        $this->actingAs($usuario);
        Validador::where('user_id', $usuario->id)->update(['activo' => false]);

        $asset = $this->asset('X-3');

        Livewire::test(ValidacionActivos::class)->call('openEdit', $asset->id)->assertSet('showModal', false);

        $this->expectException(\Modules\GestionTI\Support\Validacion\UsuarioSinValidadorException::class);
        app(\Modules\GestionTI\Support\Validacion\RegistradorValidacion::class)
            ->registrar($asset, ['ram_id' => null], 'captura', true, $usuario);
    }

    public function test_the_screen_warns_a_user_who_is_not_a_validador_and_shows_the_error_on_action(): void
    {
        $this->actingAs($this->usuarioSinValidador());

        $asset = $this->asset('X-4');

        Livewire::test(ValidacionActivos::class)
            ->assertSee('no está dado de alta como validador')
            ->assertSet('showModal', false)
            ->call('openEdit', $asset->id)
            ->assertSet('showModal', false)
            ->assertSee('Tu usuario no está dado de alta como validador. Pide que te den de alta');
    }

    public function test_a_validador_user_does_not_see_the_warning(): void
    {
        $this->actingAs($this->actingUser());

        Livewire::test(ValidacionActivos::class)->assertDontSee('no está dado de alta como validador');
    }

    public function test_saving_without_changes_and_without_validating_registers_nothing(): void
    {
        $this->actingAs($this->actingUser());

        $asset = $this->completo('G-3');

        Livewire::test(ValidacionActivos::class)
            ->call('openEdit', $asset->id)
            ->set('form.marcar_validado', false)
            ->call('save')
            ->assertHasNoErrors();

        $this->assertSame(0, \Modules\GestionTI\Models\AssetValidationLog::count());
        $this->assertSame(0, \Modules\GestionTI\Models\AssetCompliance::where('asset_id', $asset->id)->count());
    }

    public function test_validating_without_changing_anything_still_registers_the_validation(): void
    {
        $usuario = $this->actingUser();
        $this->actingAs($usuario);

        $asset = $this->completo('G-4');

        Livewire::test(ValidacionActivos::class)
            ->call('openEdit', $asset->id)
            ->call('save')
            ->assertHasNoErrors();

        $log = \Modules\GestionTI\Models\AssetValidationLog::where('asset_id', $asset->id)->firstOrFail();
        $this->assertNull($log->cambios);
        $this->assertTrue($log->validacion_fisica);
        $this->assertTrue($asset->fresh()->estaValidadoFisicamente());
        $this->assertNotNull(\Modules\GestionTI\Models\AssetCompliance::where('asset_id', $asset->id)->value('validado_por_id'));
    }

    public function test_capture_without_the_checkbox_is_logged_but_does_not_mark_the_asset_validated(): void
    {
        $this->actingAs($this->actingUser());

        $asset = $this->asset('G-5');

        Livewire::test(ValidacionActivos::class)
            ->call('openEdit', $asset->id)
            ->set('form.ram_id', Ram::create(['nombre' => '4 GB'])->id)
            ->set('form.marcar_validado', false)
            ->call('save');

        $log = \Modules\GestionTI\Models\AssetValidationLog::where('asset_id', $asset->id)->firstOrFail();
        $this->assertSame('captura', $log->accion);
        $this->assertFalse($log->validacion_fisica);
        $this->assertFalse($asset->fresh()->estaValidadoFisicamente());
        // Aun así es "el último que actualizó el activo".
        $this->assertNotNull(\Modules\GestionTI\Models\AssetCompliance::where('asset_id', $asset->id)->value('validado_por_id'));
    }

    public function test_validado_por_always_reflects_the_last_user_who_updated_the_asset(): void
    {
        $primero = $this->actingUser();
        $segundo = User::factory()->create(['is_active' => true, 'name' => 'Segundo Usuario']);
        $segundo->assignRole('Almacén/TI');
        Validador::create(['nombre' => 'Segundo Usuario', 'user_id' => $segundo->id, 'activo' => true]);

        $asset = $this->asset('G-6');

        $this->actingAs($primero);
        Livewire::test(ValidacionActivos::class)->call('openEdit', $asset->id)->set('form.ram_id', Ram::create(['nombre' => '8 GB'])->id)->call('save');

        $this->actingAs($segundo);
        Livewire::test(ValidacionActivos::class)->call('openEdit', $asset->id)->set('form.ram_id', Ram::create(['nombre' => '16 GB'])->id)->call('save');

        $validadorSegundo = Validador::where('user_id', $segundo->id)->firstOrFail();
        $this->assertSame($validadorSegundo->id, \Modules\GestionTI\Models\AssetCompliance::where('asset_id', $asset->id)->value('validado_por_id'));
        $this->assertSame(2, \Modules\GestionTI\Models\AssetValidationLog::where('asset_id', $asset->id)->count());
        $this->assertEqualsCanonicalizing(
            ['Técnico de Prueba', 'Segundo Usuario'],
            \Modules\GestionTI\Models\AssetValidationLog::where('asset_id', $asset->id)->pluck('usuario_nombre')->all()
        );
    }

    public function test_removing_the_validation_is_logged_and_updates_the_last_updater(): void
    {
        $usuario = $this->usuarioQueQuita();
        $this->actingAs($usuario);

        $asset = $this->completo('G-7', ['validacion_fisica_at' => now(), 'validacion_fisica_por_user_id' => $usuario->id]);

        Livewire::test(ValidacionActivos::class)->call('quitarValidacion', $asset->id);

        $log = \Modules\GestionTI\Models\AssetValidationLog::where('asset_id', $asset->id)->firstOrFail();
        $this->assertSame('quitar_validacion', $log->accion);
        $this->assertFalse($asset->fresh()->estaValidadoFisicamente());
        $this->assertSame($log->validador_id, \Modules\GestionTI\Models\AssetCompliance::where('asset_id', $asset->id)->value('validado_por_id'));
    }

    public function test_bulk_assignment_writes_one_log_per_changed_asset_and_skips_those_that_already_have_the_value(): void
    {
        $this->actingAs($this->actingUser());

        $a = $this->asset('H-1');
        $b = $this->asset('H-2');
        $yaTiene = $this->asset('H-3', ['tipo_disco_id' => TipoDisco::where('nombre', 'Mecánico (HDD)')->value('id')]);
        $mecanico = TipoDisco::where('nombre', 'Mecánico (HDD)')->firstOrFail();

        Livewire::test(ValidacionActivos::class)
            ->set('selected', [$a->id, $b->id, $yaTiene->id])
            ->set('bulkTipoDiscoId', $mecanico->id)
            ->call('aplicarTipoDiscoLote')
            ->assertHasNoErrors();

        $logs = \Modules\GestionTI\Models\AssetValidationLog::all();
        $this->assertCount(2, $logs, 'Un registro por activo que sí cambió; el que ya lo tenía no genera log.');
        $this->assertEqualsCanonicalizing([$a->id, $b->id], $logs->pluck('asset_id')->all());
        $this->assertSame(['lote'], $logs->pluck('accion')->unique()->values()->all());
        $this->assertSame(['campo' => 'Tipo de disco', 'antes' => null, 'despues' => 'Mecánico (HDD)'], $logs->first()->cambios['tipo_disco_id']);
        $this->assertNotNull(\Modules\GestionTI\Models\AssetCompliance::where('asset_id', $a->id)->value('validado_por_id'));
    }

    public function test_the_history_modal_lists_who_changed_what(): void
    {
        $this->actingAs($this->actingUser());

        $asset = $this->completo('I-1');

        $componente = Livewire::test(ValidacionActivos::class)
            ->call('openEdit', $asset->id)
            ->set('form.ram_id', Ram::create(['nombre' => '64 GB'])->id)
            ->call('save')
            ->call('verHistorial', $asset->id)
            ->assertSet('showHistorial', true)
            ->assertSee('Historial')
            ->assertSee('Técnico de Prueba')
            ->assertSee('Validación física')
            ->assertSee('RAM:')
            ->assertSee('8 GB')
            ->assertSee('64 GB');

        $componente->call('cerrarHistorial')->assertSet('showHistorial', false);
    }

    public function test_the_ficha_de_activo_timeline_includes_the_validations(): void
    {
        $usuario = $this->actingUser();
        $this->actingAs($usuario);
        $screen = Screen::create([
            'module' => 'GestionTI', 'group_label' => 'Inventarios', 'name' => 'Ficha de Activo', 'slug' => 'gestionti-ficha-activo',
            'route_name' => 'gestionti.ficha-activo.index', 'permission_name' => 'screens.gestionti-ficha-activo.manage', 'icon' => 'clock', 'order' => 35,
        ]);
        $usuario->givePermissionTo($screen->permission_name);

        $asset = $this->completo('J-1');

        Livewire::test(ValidacionActivos::class)
            ->call('openEdit', $asset->id)
            ->set('form.ram_id', Ram::create(['nombre' => '32 GB'])->id)
            ->call('save');

        $this->get(route('gestionti.ficha-activo.show', $asset->id))
            ->assertOk()
            ->assertSee('Validación física — Técnico de Prueba')
            ->assertSee('RAM: 8 GB → 32 GB');
    }

    public function test_the_log_survives_catalog_renames_and_user_deletion(): void
    {
        $usuario = $this->actingUser();
        $this->actingAs($usuario);

        $asset = $this->completo('K-1');
        $ram = Ram::create(['nombre' => '24 GB']);

        Livewire::test(ValidacionActivos::class)
            ->call('openEdit', $asset->id)
            ->set('form.ram_id', $ram->id)
            ->call('save');

        $ram->update(['nombre' => 'Renombrada']);
        $usuario->delete();

        $log = \Modules\GestionTI\Models\AssetValidationLog::where('asset_id', $asset->id)->firstOrFail();
        $this->assertNull($log->user_id);
        $this->assertSame('Técnico de Prueba', $log->usuario_nombre, 'El nombre del usuario queda en la bitácora aunque se borre.');
        $this->assertSame('24 GB', $log->cambios['ram_id']['despues'], 'El nombre legible queda tal como estaba al validar.');
    }

    // ------------------------------------------------------------------ validación rápida (icono)

    public function test_quick_validate_confirms_a_complete_asset_without_opening_the_edit_form(): void
    {
        $usuario = $this->actingUser();
        $this->actingAs($usuario);

        $asset = $this->completo('Q-1');
        $validador = Validador::where('user_id', $usuario->id)->firstOrFail();

        Livewire::test(ValidacionActivos::class)
            ->call('validarRapido', $asset->id)
            ->assertSet('showModal', false)
            ->assertSee('Se validó físicamente Q-1');

        $asset->refresh();
        $this->assertTrue($asset->estaValidadoFisicamente());
        $this->assertSame($usuario->id, $asset->validacion_fisica_por_user_id);

        $log = \Modules\GestionTI\Models\AssetValidationLog::where('asset_id', $asset->id)->firstOrFail();
        $this->assertSame('validacion', $log->accion);
        $this->assertTrue($log->validacion_fisica);
        $this->assertNull($log->cambios, 'Validar sin cambios no modifica ningún dato.');
        $this->assertSame($validador->id, $log->validador_id);

        $compliance = \Modules\GestionTI\Models\AssetCompliance::where('asset_id', $asset->id)->firstOrFail();
        $this->assertSame($validador->id, $compliance->validado_por_id);
        $this->assertSame(\App\Support\HoraLocal::hoy()->toDateString(), \Illuminate\Support\Carbon::parse($compliance->fecha_validacion)->toDateString());
    }

    public function test_quick_validate_can_be_repeated_to_revalidate_an_already_validated_asset(): void
    {
        $this->actingAs($this->actingUser());

        $asset = $this->completo('Q-2', ['validacion_fisica_at' => now()->subYear()]);

        Livewire::test(ValidacionActivos::class)->call('validarRapido', $asset->id);

        $this->assertSame(1, \Modules\GestionTI\Models\AssetValidationLog::where('asset_id', $asset->id)->count());
        $this->assertTrue($asset->fresh()->validacion_fisica_at->isToday());
    }

    public function test_quick_validate_is_refused_when_the_asset_is_missing_data(): void
    {
        $this->actingAs($this->actingUser());

        $asset = $this->completo('Q-3', ['ram_id' => null, 'tipo_disco_id' => null]);

        Livewire::test(ValidacionActivos::class)
            ->call('validarRapido', $asset->id)
            ->assertSee('No se puede validar Q-3 sin cambios: faltan RAM, Tipo de disco');

        $this->assertFalse($asset->fresh()->estaValidadoFisicamente());
        $this->assertSame(0, \Modules\GestionTI\Models\AssetValidationLog::count());
    }

    public function test_quick_validate_is_blocked_for_a_user_who_is_not_a_validador(): void
    {
        $this->actingAs($this->usuarioSinValidador());

        $asset = $this->completo('Q-4');

        Livewire::test(ValidacionActivos::class)
            ->call('validarRapido', $asset->id)
            ->assertSee('Tu usuario no está dado de alta como validador');

        $this->assertFalse($asset->fresh()->estaValidadoFisicamente());
        $this->assertSame(0, \Modules\GestionTI\Models\AssetValidationLog::count());
    }

    public function test_quick_validate_never_applies_to_monitors(): void
    {
        $this->actingAs($this->actingUser());

        $monitor = $this->asset('Q-5', [], 'Monitor');

        $this->expectException(\Illuminate\Database\Eloquent\ModelNotFoundException::class);
        Livewire::test(ValidacionActivos::class)->call('validarRapido', $monitor->id);
    }

    public function test_the_quick_validate_icon_is_active_only_for_assets_with_complete_data_and_disabled_otherwise(): void
    {
        $this->actingAs($this->actingUser());

        $this->completo('Q-6');
        $this->asset('Q-7'); // incompleto

        $html = Livewire::test(ValidacionActivos::class)->set('estadoFilter', 'todos')->html();

        $this->assertSame(1, substr_count($html, 'validarRapido('), 'Solo el activo completo puede disparar la validación sin cambios.');
        $this->assertStringContainsString('Validar sin cambios', $html);
        // El incompleto muestra el icono deshabilitado (y se explica por qué) en vez de esconderlo.
        $this->assertStringContainsString('primero completa los datos que faltan', $html);
    }

    // ------------------------------------------------------------------ permiso para quitar validación

    public function test_a_plain_validador_cannot_remove_a_validation_and_does_not_see_the_icon(): void
    {
        $usuario = $this->actingUser(); // validador SIN el permiso
        $this->actingAs($usuario);

        $asset = $this->completo('P-1', ['validacion_fisica_at' => now(), 'validacion_fisica_por_user_id' => $usuario->id]);

        $componente = Livewire::test(ValidacionActivos::class);
        $this->assertStringNotContainsString('quitarValidacion(', $componente->html(), 'Sin permiso no se muestra el icono.');

        $componente->call('quitarValidacion', $asset->id)->assertSee('No tienes permiso para quitar validaciones');

        $this->assertTrue($asset->fresh()->estaValidadoFisicamente());
        $this->assertSame(0, \Modules\GestionTI\Models\AssetValidationLog::count());
    }

    public function test_a_validador_with_the_permission_sees_the_icon_and_can_remove_a_validation(): void
    {
        $usuario = $this->usuarioQueQuita();
        $this->actingAs($usuario);

        $asset = $this->completo('P-2', ['validacion_fisica_at' => now(), 'validacion_fisica_por_user_id' => $usuario->id]);

        $componente = Livewire::test(ValidacionActivos::class);
        $this->assertStringContainsString('quitarValidacion(', $componente->html());

        $componente->call('quitarValidacion', $asset->id);
        $this->assertFalse($asset->fresh()->estaValidadoFisicamente());
    }

    public function test_an_administrador_can_remove_a_validation_without_the_validador_flag(): void
    {
        $usuario = $this->actingUser(); // validador sin el flag…
        $usuario->assignRole(Role::findOrCreate('Administrador', 'web')); // …pero administrador
        $this->actingAs($usuario);

        $asset = $this->completo('P-3', ['validacion_fisica_at' => now(), 'validacion_fisica_por_user_id' => $usuario->id]);

        Livewire::test(ValidacionActivos::class)->call('quitarValidacion', $asset->id);

        $this->assertFalse($asset->fresh()->estaValidadoFisicamente());
    }

    public function test_an_administrador_who_is_not_a_validador_still_cannot_validate_or_remove(): void
    {
        $usuario = $this->usuarioSinValidador();
        $usuario->assignRole(Role::findOrCreate('Administrador', 'web'));
        $this->actingAs($usuario);

        $asset = $this->completo('P-4', ['validacion_fisica_at' => now()]);

        Livewire::test(ValidacionActivos::class)->call('quitarValidacion', $asset->id)->assertSee('no está dado de alta como validador');

        $this->assertTrue($asset->fresh()->estaValidadoFisicamente());
    }

    public function test_the_registrador_refuses_to_remove_a_validation_without_permission(): void
    {
        $usuario = $this->actingUser();
        $asset = $this->completo('P-5', ['validacion_fisica_at' => now()]);

        $this->expectException(\Modules\GestionTI\Support\Validacion\SinPermisoParaQuitarValidacionException::class);
        app(\Modules\GestionTI\Support\Validacion\RegistradorValidacion::class)
            ->registrar($asset, [], \Modules\GestionTI\Support\Validacion\RegistradorValidacion::ACCION_QUITAR_VALIDACION, false, $usuario);
    }

    public function test_an_inactive_validador_with_the_flag_cannot_remove_validations(): void
    {
        $usuario = $this->usuarioQueQuita();
        Validador::where('user_id', $usuario->id)->update(['activo' => false]);

        $this->assertFalse(app(\Modules\GestionTI\Support\Validacion\RegistradorValidacion::class)->puedeQuitarValidacion($usuario));
    }
}
