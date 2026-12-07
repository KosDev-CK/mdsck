<?php

namespace Modules\GestionTI\Tests\Feature\Catalogos;

use App\Models\Screen;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Modules\GestionTI\Livewire\Catalogos\Empleados;
use Modules\GestionTI\Models\Area;
use Modules\GestionTI\Models\Empleado;
use Modules\GestionTI\Models\Empresa;
use Modules\GestionTI\Models\Puesto;
use Modules\GestionTI\Models\Ubicacion;
use Modules\GestionTI\Models\UnidadNegocio;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class EmpleadosTest extends TestCase
{
    use RefreshDatabase;

    private function actingUser(): User
    {
        $screen = Screen::create([
            'module' => 'GestionTI',
            'group_label' => 'Catálogos',
            'name' => 'Empleados',
            'slug' => 'gestionti-catalogos-empleados',
            'route_name' => 'gestionti.catalogos.empleados',
            'permission_name' => 'screens.gestionti-catalogos-empleados.manage',
            'icon' => 'users',
            'order' => 11,
        ]);

        $role = Role::findOrCreate('Almacén/TI', 'web');
        $role->givePermissionTo($screen->permission_name);

        $user = User::factory()->create(['is_active' => true]);
        $user->assignRole($role);

        return $user;
    }

    public function test_route_requires_the_screen_permission(): void
    {
        $user = User::factory()->create(['is_active' => true]);

        $this->actingAs($user)->get('/catalogos/empleados')->assertForbidden();
    }

    public function test_can_create_an_empleado_with_fk_selects_populated(): void
    {
        $this->actingAs($this->actingUser());

        $puesto = Puesto::create(['nombre' => 'Analista TI']);
        $area = Area::create(['nombre' => 'Sistemas']);
        $ubicacion = Ubicacion::create(['nombre' => 'CDMX']);
        $unidadNegocio = UnidadNegocio::create(['nombre' => 'Corporativo']);
        $empresa = Empresa::create([
            'razon_social' => 'Kosmos Demo S.A. de C.V.',
            'nombre_comercial' => 'Kosmos Demo',
        ]);

        Livewire::test(Empleados::class)
            ->assertSee('Analista TI')
            ->assertSee('Sistemas')
            ->assertSee('CDMX')
            ->assertSee('Corporativo')
            ->assertSee('Kosmos Demo')
            ->call('create')
            ->set('form.numero_empleado', 'EMP-001')
            ->set('form.nombre', 'Juan Pérez')
            ->set('form.correo', 'juan.perez@example.com')
            ->set('form.puesto_id', $puesto->id)
            ->set('form.area_id', $area->id)
            ->set('form.ubicacion_id', $ubicacion->id)
            ->set('form.unidad_negocio_id', $unidadNegocio->id)
            ->set('form.empresa_id', $empresa->id)
            ->call('save')
            ->assertHasNoErrors();

        $this->assertDatabaseHas('empleados', [
            'numero_empleado' => 'EMP-001',
            'nombre' => 'Juan Pérez',
            'puesto_id' => $puesto->id,
            'area_id' => $area->id,
            'ubicacion_id' => $ubicacion->id,
            'unidad_negocio_id' => $unidadNegocio->id,
            'empresa_id' => $empresa->id,
        ]);
    }

    public function test_can_create_an_empleado_with_full_reporting_line(): void
    {
        $this->actingAs($this->actingUser());

        $jefe = Empleado::create(['numero_empleado' => 'EMP-JEFE', 'nombre' => 'Jefe Inmediato']);
        $director = Empleado::create(['numero_empleado' => 'EMP-DIR', 'nombre' => 'Directora General']);
        $directorEjecutivo = Empleado::create(['numero_empleado' => 'EMP-DIREJ', 'nombre' => 'Director Ejecutivo']);

        Livewire::test(Empleados::class)
            ->call('create')
            ->set('form.numero_empleado', 'EMP-010')
            ->set('form.nombre', 'Empleado Con Línea De Mando')
            ->set('form.jefe_inmediato_id', $jefe->id)
            ->set('form.director_id', $director->id)
            ->set('form.director_ejecutivo_id', $directorEjecutivo->id)
            ->call('save')
            ->assertHasNoErrors();

        $this->assertDatabaseHas('empleados', [
            'numero_empleado' => 'EMP-010',
            'jefe_inmediato_id' => $jefe->id,
            'director_id' => $director->id,
            'director_ejecutivo_id' => $directorEjecutivo->id,
        ]);
    }

    /**
     * Fase 4 etapa 2 (PDF de Responsiva — formato real): `rfc` es dato
     * maestro del empleado, opcional.
     */
    public function test_can_create_an_empleado_with_rfc(): void
    {
        $this->actingAs($this->actingUser());

        Livewire::test(Empleados::class)
            ->call('create')
            ->set('form.numero_empleado', 'EMP-020')
            ->set('form.nombre', 'Con RFC')
            ->set('form.rfc', 'XAXX010101000')
            ->call('save')
            ->assertHasNoErrors();

        $this->assertDatabaseHas('empleados', [
            'numero_empleado' => 'EMP-020',
            'rfc' => 'XAXX010101000',
        ]);
    }

    public function test_rfc_is_optional(): void
    {
        $this->actingAs($this->actingUser());

        Livewire::test(Empleados::class)
            ->call('create')
            ->set('form.numero_empleado', 'EMP-021')
            ->set('form.nombre', 'Sin RFC')
            ->call('save')
            ->assertHasNoErrors();

        $this->assertDatabaseHas('empleados', [
            'numero_empleado' => 'EMP-021',
            'rfc' => null,
        ]);
    }

    public function test_validation_requires_nombre_and_numero_is_optional_when_creating(): void
    {
        $this->actingAs($this->actingUser());

        Livewire::test(Empleados::class)
            ->call('create')
            ->call('save')
            ->assertHasErrors(['form.nombre'])
            ->assertHasNoErrors(['form.numero_empleado']);
    }

    public function test_can_save_leaving_optional_fk_selects_unassigned(): void
    {
        $this->actingAs($this->actingUser());

        Livewire::test(Empleados::class)
            ->call('create')
            ->set('form.numero_empleado', 'EMP-300')
            ->set('form.nombre', 'Sin Asignaciones')
            ->set('form.puesto_id', '')
            ->set('form.area_id', '')
            ->set('form.ubicacion_id', '')
            ->set('form.unidad_negocio_id', '')
            ->set('form.empresa_id', '')
            ->set('form.jefe_inmediato_id', '')
            ->set('form.director_id', '')
            ->set('form.director_ejecutivo_id', '')
            ->call('save')
            ->assertHasNoErrors();

        $this->assertDatabaseHas('empleados', [
            'numero_empleado' => 'EMP-300',
            'puesto_id' => null,
            'area_id' => null,
            'ubicacion_id' => null,
            'unidad_negocio_id' => null,
            'empresa_id' => null,
            'jefe_inmediato_id' => null,
            'director_id' => null,
            'director_ejecutivo_id' => null,
        ]);
    }

    public function test_numero_empleado_must_be_unique(): void
    {
        $this->actingAs($this->actingUser());

        Empleado::create(['numero_empleado' => 'EMP-100', 'nombre' => 'Existente']);

        Livewire::test(Empleados::class)
            ->call('create')
            ->set('form.numero_empleado', 'EMP-100')
            ->set('form.nombre', 'Duplicado')
            ->call('save')
            ->assertHasErrors(['form.numero_empleado']);
    }

    public function test_editing_an_empleado_keeps_its_own_numero_empleado_valid(): void
    {
        $this->actingAs($this->actingUser());

        $empleado = Empleado::create(['numero_empleado' => 'EMP-200', 'nombre' => 'Sin cambios']);

        Livewire::test(Empleados::class)
            ->call('edit', $empleado->id)
            ->set('form.nombre', 'Sin cambios actualizado')
            ->call('save')
            ->assertHasNoErrors();
    }

    public function test_can_edit_and_reassign_fks(): void
    {
        $this->actingAs($this->actingUser());

        $puestoUno = Puesto::create(['nombre' => 'Analista TI']);
        $puestoDos = Puesto::create(['nombre' => 'Coordinador TI']);

        $empleado = Empleado::create([
            'numero_empleado' => 'EMP-002',
            'nombre' => 'María López',
            'puesto_id' => $puestoUno->id,
        ]);

        Livewire::test(Empleados::class)
            ->call('edit', $empleado->id)
            ->assertSet('form.puesto_id', $puestoUno->id)
            ->set('form.puesto_id', $puestoDos->id)
            ->set('form.nombre', 'María López Actualizada')
            ->call('save')
            ->assertHasNoErrors();

        $this->assertDatabaseHas('empleados', [
            'id' => $empleado->id,
            'nombre' => 'María López Actualizada',
            'puesto_id' => $puestoDos->id,
        ]);
    }

    public function test_jefe_inmediato_options_exclude_self_when_editing(): void
    {
        $this->actingAs($this->actingUser());

        $empleado = Empleado::create([
            'numero_empleado' => 'EMP-003',
            'nombre' => 'Carlos Ruiz',
        ]);

        $otro = Empleado::create([
            'numero_empleado' => 'EMP-004',
            'nombre' => 'Ana Torres',
        ]);

        $editingHtml = Livewire::test(Empleados::class)
            ->call('edit', $empleado->id)
            ->html();

        $this->assertStringContainsString('<option value="'.$otro->id.'">Ana Torres</option>', $editingHtml);
        $this->assertStringNotContainsString('<option value="'.$empleado->id.'">Carlos Ruiz</option>', $editingHtml);

        // Al crear uno nuevo (sin editingId), ambos deben estar disponibles como jefe inmediato.
        $creatingHtml = Livewire::test(Empleados::class)
            ->call('create')
            ->html();

        $this->assertStringContainsString('<option value="'.$otro->id.'">Ana Torres</option>', $creatingHtml);
        $this->assertStringContainsString('<option value="'.$empleado->id.'">Carlos Ruiz</option>', $creatingHtml);
    }

    public function test_director_options_exclude_self_when_editing(): void
    {
        $this->actingAs($this->actingUser());

        $empleado = Empleado::create([
            'numero_empleado' => 'EMP-006',
            'nombre' => 'Beatriz Sánchez',
        ]);

        $otro = Empleado::create([
            'numero_empleado' => 'EMP-007',
            'nombre' => 'Roberto Díaz',
        ]);

        // El select de Director reutiliza la misma colección `empleadoOptions`
        // que Jefe inmediato/Director Ejecutivo — basta con confirmar que la
        // exclusión del propio registro al editar se sigue cumpliendo.
        $editingHtml = Livewire::test(Empleados::class)
            ->call('edit', $empleado->id)
            ->html();

        $this->assertStringContainsString('<option value="'.$otro->id.'">Roberto Díaz</option>', $editingHtml);
        $this->assertStringNotContainsString('<option value="'.$empleado->id.'">Beatriz Sánchez</option>', $editingHtml);
    }

    public function test_director_ejecutivo_options_exclude_self_when_editing(): void
    {
        $this->actingAs($this->actingUser());

        $empleado = Empleado::create([
            'numero_empleado' => 'EMP-008',
            'nombre' => 'Fernando Castro',
        ]);

        $otro = Empleado::create([
            'numero_empleado' => 'EMP-009',
            'nombre' => 'Patricia Vega',
        ]);

        $editingHtml = Livewire::test(Empleados::class)
            ->call('edit', $empleado->id)
            ->html();

        $this->assertStringContainsString('<option value="'.$otro->id.'">Patricia Vega</option>', $editingHtml);
        $this->assertStringNotContainsString('<option value="'.$empleado->id.'">Fernando Castro</option>', $editingHtml);
    }

    public function test_can_toggle_activo(): void
    {
        $this->actingAs($this->actingUser());

        $empleado = Empleado::create([
            'numero_empleado' => 'EMP-005',
            'nombre' => 'Luis Gómez',
        ]);

        Livewire::test(Empleados::class)
            ->call('toggleActivo', $empleado->id);

        $this->assertFalse($empleado->fresh()->activo);
    }

    public function test_can_delete_an_empleado_without_dependents(): void
    {
        $this->actingAs($this->actingUser());

        $empleado = Empleado::create(['numero_empleado' => 'EMP-500', 'nombre' => 'Sin Dependientes']);

        Livewire::test(Empleados::class)->call('delete', $empleado->id);

        $this->assertDatabaseMissing('empleados', ['id' => $empleado->id]);
    }

    /**
     * asset_assignments.empleado_id es restrictOnDelete (ver migración
     * 2026_08_31_000003_create_asset_assignments_table) — este es el caso
     * real, no solo defensivo, que justifica el try/catch en delete().
     */
    public function test_cannot_delete_an_empleado_referenced_by_an_asset_assignment(): void
    {
        $this->actingAs($this->actingUser());

        $empleado = Empleado::create(['numero_empleado' => 'EMP-501', 'nombre' => 'Con Asignación']);

        $tipoEquipo = \Modules\GestionTI\Models\TipoEquipo::create(['nombre' => 'Laptop']);
        $estatus = \Modules\GestionTI\Models\EstatusActivo::create(['codigo' => 'asignado', 'nombre' => 'Asignado']);
        $asset = \Modules\GestionTI\Models\Asset::create([
            'codigo' => 'KOS-TEST-000001',
            'tipo_equipo_id' => $tipoEquipo->id,
            'origen_tipo' => 'ajuste_manual',
            'estatus_id' => $estatus->id,
        ]);

        \Modules\GestionTI\Models\AssetAssignment::create([
            'asset_id' => $asset->id,
            'empleado_id' => $empleado->id,
        ]);

        Livewire::test(Empleados::class)
            ->call('delete', $empleado->id)
            ->assertSee('No se puede eliminar');

        $this->assertDatabaseHas('empleados', ['id' => $empleado->id]);
    }

    public function test_creating_without_numero_assigns_consecutive_provisional_numbers(): void
    {
        $this->actingAs($this->actingUser());

        Livewire::test(Empleados::class)
            ->call('create')
            ->set('form.nombre', 'Sin Número Uno')
            ->call('save')
            ->assertHasNoErrors()
            ->call('create')
            ->set('form.numero_empleado', '')
            ->set('form.nombre', 'Sin Número Dos')
            ->call('save')
            ->assertHasNoErrors();

        $this->assertDatabaseHas('empleados', ['nombre' => 'Sin Número Uno', 'numero_empleado' => '999001']);
        $this->assertDatabaseHas('empleados', ['nombre' => 'Sin Número Dos', 'numero_empleado' => '999002']);
    }

    public function test_creating_with_own_numero_keeps_it(): void
    {
        $this->actingAs($this->actingUser());

        Livewire::test(Empleados::class)
            ->call('create')
            ->set('form.numero_empleado', '12345')
            ->set('form.nombre', 'Con Número')
            ->call('save')
            ->assertHasNoErrors();

        $this->assertDatabaseHas('empleados', ['nombre' => 'Con Número', 'numero_empleado' => '12345']);
        $this->assertDatabaseMissing('empleados', ['numero_empleado' => '999001']);
    }

    public function test_editing_cannot_leave_numero_empleado_empty(): void
    {
        $this->actingAs($this->actingUser());

        $empleado = Empleado::create(['numero_empleado' => '999001', 'nombre' => 'Provisional']);

        Livewire::test(Empleados::class)
            ->call('edit', $empleado->id)
            ->set('form.numero_empleado', '')
            ->call('save')
            ->assertHasErrors(['form.numero_empleado']);

        $this->assertSame('999001', $empleado->fresh()->numero_empleado);
    }

    public function test_provisional_numero_can_be_replaced_by_the_real_one_keeping_the_record(): void
    {
        $this->actingAs($this->actingUser());

        $empleado = Empleado::create(['numero_empleado' => '999001', 'nombre' => 'Provisional']);

        Livewire::test(Empleados::class)
            ->call('edit', $empleado->id)
            ->set('form.numero_empleado', '45678')
            ->call('save')
            ->assertHasNoErrors();

        $this->assertSame('45678', $empleado->fresh()->numero_empleado);
        $this->assertSame(1, Empleado::count());
    }

    public function test_can_save_and_clear_nivel_jerarquico(): void
    {
        $this->actingAs($this->actingUser());

        $component = Livewire::test(Empleados::class)
            ->call('create')
            ->set('form.numero_empleado', 'EMP-700')
            ->set('form.nombre', 'Directora')
            ->set('form.nivel_jerarquico', Empleado::NIVEL_DIRECTOR)
            ->call('save')
            ->assertHasNoErrors();

        $empleado = Empleado::where('numero_empleado', 'EMP-700')->firstOrFail();
        $this->assertSame(Empleado::NIVEL_DIRECTOR, $empleado->nivel_jerarquico);

        $component
            ->call('edit', $empleado->id)
            ->assertSet('form.nivel_jerarquico', Empleado::NIVEL_DIRECTOR)
            ->set('form.nivel_jerarquico', '')
            ->call('save')
            ->assertHasNoErrors();

        $this->assertNull($empleado->fresh()->nivel_jerarquico);
    }

    public function test_nivel_jerarquico_must_be_a_valid_level(): void
    {
        $this->actingAs($this->actingUser());

        Livewire::test(Empleados::class)
            ->call('create')
            ->set('form.numero_empleado', 'EMP-701')
            ->set('form.nombre', 'Nivel Inválido')
            ->set('form.nivel_jerarquico', 'rey')
            ->call('save')
            ->assertHasErrors(['form.nivel_jerarquico']);
    }

    /** Nombres de la tabla (no del HTML: los selects de línea de mando también listan empleados). */
    private function nombresListados($component): array
    {
        return $component->viewData('records')->pluck('nombre')->sort()->values()->all();
    }

    public function test_can_filter_by_nivel(): void
    {
        $this->actingAs($this->actingUser());

        Empleado::create(['numero_empleado' => 'N-1', 'nombre' => 'Ejecutivo Uno', 'nivel_jerarquico' => Empleado::NIVEL_DIRECTOR_EJECUTIVO]);
        Empleado::create(['numero_empleado' => 'N-2', 'nombre' => 'Gerente Dos', 'nivel_jerarquico' => Empleado::NIVEL_JEFE_GERENTE]);
        Empleado::create(['numero_empleado' => 'N-3', 'nombre' => 'Colaborador Tres']);

        $component = Livewire::test(Empleados::class);
        $this->assertSame(['Colaborador Tres', 'Ejecutivo Uno', 'Gerente Dos'], $this->nombresListados($component));

        $component->set('nivel', Empleado::NIVEL_JEFE_GERENTE);
        $this->assertSame(['Gerente Dos'], $this->nombresListados($component));

        $component->set('nivel', 'ninguno');
        $this->assertSame(['Colaborador Tres'], $this->nombresListados($component));

        $component->set('nivel', '');
        $this->assertCount(3, $component->viewData('records'));
    }

    public function test_can_filter_only_provisional_numbers(): void
    {
        $this->actingAs($this->actingUser());

        Empleado::create(['numero_empleado' => '999001', 'nombre' => 'Persona Provisional']);
        Empleado::create(['numero_empleado' => '123456', 'nombre' => 'Persona Seis Dígitos']);
        Empleado::create(['numero_empleado' => 'EMP-900', 'nombre' => 'Persona Alfanumérica']);

        $component = Livewire::test(Empleados::class)->assertSee('Número provisional');

        $component->set('soloProvisionales', true);
        $this->assertSame(['Persona Provisional'], $this->nombresListados($component));

        $component->set('soloProvisionales', false);
        $this->assertCount(3, $component->viewData('records'));
    }

    public function test_screen_is_seeded_and_visible_to_administrador(): void
    {
        $this->artisan('module:seed', ['module' => 'GestionTI']);

        $this->assertDatabaseHas('screens', [
            'slug' => 'gestionti-catalogos-empleados',
            'route_name' => 'gestionti.catalogos.empleados',
        ]);

        $admin = Role::findOrCreate('Administrador', 'web');
        $this->assertTrue($admin->hasPermissionTo('screens.gestionti-catalogos-empleados.manage'));

        $screen = Screen::where('slug', 'gestionti-catalogos-empleados')->first();
        $this->assertNotNull($screen);
    }
}
