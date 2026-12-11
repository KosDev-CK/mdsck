<?php

namespace Modules\GestionTI\Tests\Feature\Inventarios;

use App\Models\Screen;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Livewire\Livewire;
use Modules\GestionTI\Livewire\Inventarios\RenovacionTecnologica;
use Modules\GestionTI\Models\Almacenamiento;
use Modules\GestionTI\Models\Asset;
use Modules\GestionTI\Models\AssetAssignment;
use Modules\GestionTI\Models\Empleado;
use Modules\GestionTI\Models\EstatusActivo;
use Modules\GestionTI\Models\Ram;
use Modules\GestionTI\Models\SistemaOperativo;
use Modules\GestionTI\Models\TipoDisco;
use Modules\GestionTI\Models\TipoEquipo;
use Modules\GestionTI\Support\Renovacion\ObsolescenciaCalculator;
use Tests\TestCase;

class RenovacionTecnologicaTest extends TestCase
{
    use RefreshDatabase;

    private function user(bool $conPermiso = true): User
    {
        Screen::firstOrCreate(['slug' => 'gestionti-renovacion-tecnologica'], [
            'module' => 'GestionTI',
            'group_label' => 'Inventarios',
            'name' => 'Renovación Tecnológica',
            'route_name' => 'gestionti.renovacion-tecnologica.index',
            'permission_name' => 'screens.gestionti-renovacion-tecnologica.manage',
            'icon' => 'arrow-path',
            'order' => 37,
        ]);

        $user = User::factory()->create(['is_active' => true]);
        if ($conPermiso) {
            $user->givePermissionTo('screens.gestionti-renovacion-tecnologica.manage');
        }

        return $user;
    }

    private function asset(string $tipo = 'Laptop', string $estatus = 'en_stock', array $extra = []): Asset
    {
        $t = TipoEquipo::firstOrCreate(['nombre' => $tipo]);
        $e = EstatusActivo::firstOrCreate(['codigo' => $estatus], ['nombre' => $estatus]);

        return Asset::create(array_merge([
            'codigo' => 'KOS-X-'.str_pad((string) (Asset::count() + 1), 6, '0', STR_PAD_LEFT),
            'tipo_equipo_id' => $t->id,
            'origen_tipo' => 'migracion_historica',
            'estatus_id' => $e->id,
        ], $extra));
    }

    public function test_requires_permission(): void
    {
        $this->actingAs($this->user(false))->get(route('gestionti.renovacion-tecnologica.index'))->assertForbidden();
        $this->actingAs($this->user())->get(route('gestionti.renovacion-tecnologica.index'))->assertOk()->assertSee('Actualizar');
    }

    public function test_datos_only_include_computing_equipment_not_decommissioned(): void
    {
        $this->asset('Laptop');
        $this->asset('PC de Escritorio');
        $this->asset('Monitor');
        $this->asset('Laptop', 'baja');

        $filas = Livewire::actingAs($this->user())->test(RenovacionTecnologica::class)->instance()->datos()['filas'];

        $this->assertCount(2, $filas);
        $this->assertEqualsCanonicalizing(['Laptop', 'PC de Escritorio'], array_column($filas, 'tipo'));
    }

    public function test_datos_reflect_changes_on_next_call(): void
    {
        $asset = $this->asset('Laptop', 'en_stock', [
            'fecha_alta_stock' => Carbon::now()->subYears(12)->toDateString(),
            'ram_id' => Ram::create(['nombre' => '4.00 Gb'])->id,
            'almacenamiento_id' => Almacenamiento::create(['nombre' => '256 Gb'])->id,
            'tipo_disco_id' => TipoDisco::firstOrCreate(['nombre' => TipoDisco::MECANICO])->id,
            'sistema_operativo_id' => SistemaOperativo::create(['nombre' => 'Windows 10'])->id,
        ]);

        $component = Livewire::actingAs($this->user())->test(RenovacionTecnologica::class)->instance();

        $antes = $component->datos()['filas'][0];
        $this->assertSame('P1', $antes['prio']);
        $this->assertSame('Sin asignar', $antes['nom']);

        // Se renueva el equipo y se asigna a una persona: la siguiente lectura lo refleja sin importar nada.
        $asset->update([
            'fecha_alta_stock' => Carbon::now()->subMonths(2)->toDateString(),
            'ram_id' => Ram::create(['nombre' => '16.00 Gb'])->id,
            'almacenamiento_id' => Almacenamiento::create(['nombre' => '512 Gb'])->id,
            'tipo_disco_id' => TipoDisco::firstOrCreate(['nombre' => TipoDisco::SSD])->id,
            'sistema_operativo_id' => SistemaOperativo::create(['nombre' => 'Windows 11 Pro'])->id,
        ]);
        $empleado = Empleado::create(['numero_empleado' => '1001', 'nombre' => 'Ana Prueba']);
        AssetAssignment::create(['asset_id' => $asset->id, 'empleado_id' => $empleado->id, 'fecha_asignacion' => now()->toDateString(), 'sic_folio' => 'SIC-1']);

        $despues = $component->datos()['filas'][0];
        $this->assertSame('OK', $despues['prio']);
        $this->assertSame(0, $despues['pts']);
        $this->assertSame('Ana Prueba', $despues['nom']);
    }

    public function test_returned_assignment_is_ignored(): void
    {
        $asset = $this->asset();
        $empleado = Empleado::create(['numero_empleado' => '1002', 'nombre' => 'Luis Prueba']);
        AssetAssignment::create(['asset_id' => $asset->id, 'empleado_id' => $empleado->id, 'fecha_asignacion' => '2026-01-01', 'fecha_devolucion' => '2026-02-01', 'sic_folio' => 'SIC-2']);

        $fila = Livewire::actingAs($this->user())->test(RenovacionTecnologica::class)->instance()->datos()['filas'][0];

        $this->assertSame('Sin asignar', $fila['nom']);
    }

    public function test_calculator_matches_original_rules(): void
    {
        $hoy = Carbon::parse('2026-11-18');

        // Ejemplo del dashboard original: 5.4 años, 8 GB, "500 Gb", Windows 11, SSD → 6 pts, P3.
        $r = ObsolescenciaCalculator::evaluar(Carbon::parse('2021-06-20'), '8.00 Gb', '256 Gb SSD | 500 Gb', 'SSD', 'Windows 11', $hoy);
        $this->assertSame(6, $r['pts']);
        $this->assertSame('P3', $r['prio']);
        $this->assertSame('5 - 8 años', $r['band']);

        // Todo sin dato: 1 (fecha) + 1 (RAM) + 1 (disco) + 1 (S.O.) = 4 → P3.
        $r = ObsolescenciaCalculator::evaluar(null, 'Por validar', 'Por validar', null, null, $hoy);
        $this->assertSame(4, $r['pts']);
        $this->assertSame('P3', $r['prio']);
        $this->assertSame('Sin fecha', $r['band']);

        // Más de 10 años fuerza P1 aunque el puntaje sea menor a 10.
        $r = ObsolescenciaCalculator::evaluar(Carbon::parse('2015-01-01'), '16 GB', '512 Gb', 'SSD', 'Windows 11', $hoy);
        $this->assertSame(6, $r['pts']);
        $this->assertSame('P1', $r['prio']);

        // Windows 7 fuerza P1.
        $r = ObsolescenciaCalculator::evaluar(Carbon::parse('2025-01-01'), '16 GB', '512 Gb', 'SSD', 'Windows 7', $hoy);
        $this->assertSame('P1', $r['prio']);

        // Equipo sano: 0 puntos.
        $r = ObsolescenciaCalculator::evaluar(Carbon::parse('2025-06-01'), '16 GB', '1 TB', 'NVMe', 'Windows 11 Pro', $hoy);
        $this->assertSame(0, $r['pts']);
        $this->assertSame('OK', $r['prio']);
        $this->assertSame('Cumple criterios', $r['motivos']);

        // HDD suma 2; Windows 11 Home suma 3 (y no cuenta como "menor a Win 11").
        $r = ObsolescenciaCalculator::evaluar(Carbon::parse('2025-06-01'), '16 GB', '1 TB', 'Mecánico (HDD)', 'Windows 11 Home', $hoy);
        $this->assertSame(5, $r['pts']);
        $this->assertSame(1, $r['f_hdd']);
        $this->assertSame(0, $r['f_so']);
        $this->assertSame('Windows 11 Home', $r['socat']);
    }

    public function test_os_classifier_handles_abbreviations(): void
    {
        $this->assertSame('Windows 11', ObsolescenciaCalculator::clasificarSo('W11')['socat']);
        $this->assertSame('Windows 10', ObsolescenciaCalculator::clasificarSo('Windows 10 Pro')['socat']);
        $this->assertSame('Windows 8', ObsolescenciaCalculator::clasificarSo('Windows 8.1')['socat']);
        $this->assertSame('macOS/iOS', ObsolescenciaCalculator::clasificarSo('macOS Sonoma')['socat']);
        $this->assertSame('Otro/Sin dato', ObsolescenciaCalculator::clasificarSo('Ubuntu')['socat']);
    }
}
