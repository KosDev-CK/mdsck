<?php

namespace Modules\GestionTI\Tests\Feature;

use Illuminate\Console\Command;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Modules\GestionTI\Models\Asset;
use Modules\GestionTI\Models\AssetAssignment;
use Modules\GestionTI\Models\AssetCompliance;
use Modules\GestionTI\Models\EbsRequisition;
use Modules\GestionTI\Models\Empleado;
use Modules\GestionTI\Models\EstatusActivo;
use Modules\GestionTI\Models\Modelo;
use Modules\GestionTI\Models\Puesto;
use Modules\GestionTI\Models\TipoEquipo;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx as XlsxWriter;
use App\Models\User;
use Tests\TestCase;

/**
 * Cubre el comando `gestionti:importar-historico` contra un fixture sintético
 * pequeño (no el Excel histórico real de 3799 filas, deliberadamente — ver
 * docs/gestionti-progreso.md). El fixture cubre: una fila limpia, un Tipo
 * fuera de alcance, un jefe inmediato ambiguo, un costo "#N/A", una
 * Adquisición no numérica, un empleado que aparece en 2 filas, una fila sin
 * número de empleado, una fila sin Tipo, y un Modelo sin Marca.
 */
class ImportarHistoricoCommandTest extends TestCase
{
    use RefreshDatabase;

    private string $fixturePath;

    private array $reportPaths = [];

    private array $extraFiles = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->fixturePath = $this->buildFixtureWorkbook();
    }

    protected function tearDown(): void
    {
        if (is_file($this->fixturePath)) {
            unlink($this->fixturePath);
        }

        foreach (array_merge($this->reportPaths, $this->extraFiles) as $path) {
            if (is_file($path)) {
                unlink($path);
            }
        }

        parent::tearDown();
    }

    private function reportPath(string $suffix): string
    {
        $path = sys_get_temp_dir().DIRECTORY_SEPARATOR.'gestionti_reporte_'.$suffix.'_'.uniqid().'.xlsx';
        $this->reportPaths[] = $path;

        return $path;
    }

    public function test_missing_file_fails_gracefully(): void
    {
        $exitCode = Artisan::call('gestionti:importar-historico', [
            '--path' => sys_get_temp_dir().'/no-existe-'.uniqid().'.xlsx',
            '--dry-run' => true,
        ]);

        $this->assertSame(Command::FAILURE, $exitCode);
    }

    public function test_fails_clearly_when_base_estatus_catalog_is_not_seeded(): void
    {
        // Deliberadamente NO se corre `module:seed GestionTI` en este test —
        // sin los 5 códigos base de EstatusActivo el comando debe abortar con
        // un mensaje claro en vez de tronar a mitad de la importación.
        $reportPath = $this->reportPath('sin-seed');

        $exitCode = Artisan::call('gestionti:importar-historico', [
            '--path' => $this->fixturePath,
            '--dry-run' => true,
            '--report' => $reportPath,
        ]);

        $this->assertSame(Command::FAILURE, $exitCode);
        $this->assertStringContainsString('estatus base', Artisan::output());
        $this->assertFileDoesNotExist($reportPath);
    }

    public function test_dry_run_rolls_back_and_still_produces_reconciliation_report(): void
    {
        $this->artisan('module:seed', ['module' => 'GestionTI']);

        $reportPath = $this->reportPath('dry-run');

        $exitCode = Artisan::call('gestionti:importar-historico', [
            '--path' => $this->fixturePath,
            '--dry-run' => true,
            '--report' => $reportPath,
        ]);

        $this->assertSame(Command::SUCCESS, $exitCode);
        $this->assertStringContainsString('DRY-RUN completo', Artisan::output());

        // Nada debe persistir tras el rollback.
        $this->assertSame(0, Empleado::count());
        $this->assertSame(0, Asset::count());
        $this->assertSame(0, AssetCompliance::count());
        $this->assertSame(0, AssetAssignment::count());
        $this->assertSame(0, Puesto::count());

        $this->assertFileExists($reportPath);

        $spreadsheet = IOFactory::load($reportPath);
        $this->assertNotFalse($spreadsheet->getSheetByName('Resumen'));

        $jerarquia = $spreadsheet->getSheetByName('Jerarquia no resuelta');
        $this->assertNotFalse($jerarquia);
        $found = false;
        for ($row = 2; $row <= $jerarquia->getHighestRow(); $row++) {
            if ((string) $jerarquia->getCell('A'.$row)->getValue() === '1003'
                && $jerarquia->getCell('E'.$row)->getValue() === 'ambiguo') {
                $found = true;
                break;
            }
        }
        $this->assertTrue($found, 'Se esperaba una fila ambigua para el empleado 1003 (jefe "Pedro Ruiz").');

        $estatus = $spreadsheet->getSheetByName('Estatus no mapeados');
        $this->assertGreaterThanOrEqual(2, $estatus->getHighestRow()); // encabezado + al menos 1 fila (SN009, "Pendiente por analisis")

        $modelos = $spreadsheet->getSheetByName('Modelos omitidos');
        $this->assertGreaterThanOrEqual(2, $modelos->getHighestRow());

        $sinTipo = $spreadsheet->getSheetByName('Filas sin tipo equipo');
        $this->assertGreaterThanOrEqual(2, $sinTipo->getHighestRow());

        $sinEmpleado = $spreadsheet->getSheetByName('Filas sin empleado');
        $this->assertGreaterThanOrEqual(2, $sinEmpleado->getHighestRow());
    }

    public function test_real_run_persists_expected_records_and_resolves_hierarchy(): void
    {
        $this->artisan('module:seed', ['module' => 'GestionTI']);

        $reportPath = $this->reportPath('real-run');

        $exitCode = Artisan::call('gestionti:importar-historico', [
            '--path' => $this->fixturePath,
            '--report' => $reportPath,
        ]);

        $this->assertSame(Command::SUCCESS, $exitCode);
        $this->assertStringContainsString('Importación completada y confirmada', Artisan::output());

        // 9 números de empleado distintos entre las 10 filas con columna A no vacía
        // (1001 aparece 2 veces => 1 creado + 1 actualizado).
        $this->assertSame(9, Empleado::count());

        // 11 filas totales - 1 sin Tipo (FK requerida, no se puede crear el Asset) = 10.
        $this->assertSame(10, Asset::count());
        $this->assertSame(10, AssetCompliance::count());

        // De esos 10 Assets, 1 corresponde a la fila sin número de empleado.
        $this->assertSame(9, AssetAssignment::count());

        $juanPerez = Empleado::where('numero_empleado', '1001')->firstOrFail();
        $this->assertSame(2, $juanPerez->assetAssignments()->count());
        $this->assertSame('Juan Perez', $juanPerez->nombre);

        $mariaLopez = Empleado::where('numero_empleado', '1002')->firstOrFail();
        $this->assertSame($mariaLopez->id, $juanPerez->jefe_inmediato_id, 'El jefe de Juan Perez debía resolverse sin ambigüedad a Maria Lopez.');

        $lauraSanchez = Empleado::where('numero_empleado', '1003')->firstOrFail();
        $this->assertNull($lauraSanchez->jefe_inmediato_id, 'El jefe "Pedro Ruiz" es ambiguo (2 empleados con ese nombre) y no debe resolverse.');

        // Homologación de Tipo de Equipo.
        $laptop = TipoEquipo::where('nombre', 'Laptop')->firstOrFail();
        $this->assertTrue((bool) $laptop->en_alcance);

        $desktop = TipoEquipo::where('nombre', 'PC de Escritorio')->firstOrFail();
        $this->assertTrue((bool) $desktop->en_alcance);

        $monitor = TipoEquipo::where('nombre', 'Monitor')->firstOrFail();
        $this->assertTrue((bool) $monitor->en_alcance);

        $bascula = TipoEquipo::where('nombre', 'Báscula')->firstOrFail();
        $this->assertFalse((bool) $bascula->en_alcance);

        // Códigos KOS-<SLUG>-###### secuenciales por tipo.
        $this->assertDatabaseHas('assets', ['codigo' => 'KOS-LAPTOP-000001']);
        $this->assertDatabaseHas('assets', ['codigo' => 'KOS-DESKTOP-000001']);
        $this->assertDatabaseHas('assets', ['codigo' => 'KOS-MONITOR-000001']);
        $this->assertDatabaseHas('assets', ['codigo' => 'KOS-BASCULA-000001']);

        // Costo "#N/A" (fila de Carlos Vega, serie SN006) se guarda como null, no truena.
        $costoNulo = Asset::where('numero_serie', 'SN006')->firstOrFail();
        $this->assertNull($costoNulo->costo_adquisicion);

        // Adquisición "En validación" (fila de Sofia Torres, serie SN007) no es fecha válida -> null.
        $fechaInvalida = Asset::where('numero_serie', 'SN007')->firstOrFail();
        $this->assertNull($fechaInvalida->fecha_alta_stock);

        // Estatus "Prestamo" tiene su propio estatus en el catálogo (se crea al importar).
        $this->assertSame('prestamo', $fechaInvalida->estatus->codigo);
        $this->assertSame('Préstamo', $fechaInvalida->estatus->nombre);

        // Modelo sin Marca (Elena Castro, "Latitude X1") se omite, no se crea.
        $this->assertFalse(Modelo::where('nombre', 'Latitude X1')->exists());
        $elenaAsset = Asset::where('numero_serie', 'SN010')->firstOrFail();
        $this->assertNull($elenaAsset->marca_id);
        $this->assertNull($elenaAsset->modelo_id);

        // Fila sin Tipo (Diego Ramirez) no genera Asset, pero el Empleado sí existe.
        $this->assertTrue(Empleado::where('numero_empleado', '1006')->exists());
        $this->assertFalse(Asset::where('numero_serie', 'SN-SIN-TIPO')->exists());

        // Procesador / RAM / almacenamiento / SO son FKs a sus catálogos (ya no texto
        // dentro de `especificaciones`) — fusionar o renombrar un valor llega a todos.
        $primero = Asset::where('numero_serie', 'SN001')->firstOrFail();
        $this->assertSame('i5', $primero->procesador?->nombre);
        // Los valores nuevos se dan de alta con el nombre uniforme ("8Gb" → "8 GB"), ver FormatoEspecificacion.
        $this->assertSame('8 GB', $primero->ram?->nombre);
        $this->assertSame('256 GB SSD', $primero->almacenamiento?->nombre);
        $this->assertSame('W10', $primero->sistemaOperativo?->nombre);
        $this->assertArrayNotHasKey('procesador', $primero->especificaciones ?? []);
        $this->assertArrayNotHasKey('sistema_operativo', $primero->especificaciones ?? []);
        // Lo demás de la ficha sigue en el JSON.
        $this->assertSame('HOST001', $primero->especificaciones['hostname']);

        // Fila sin procesador/RAM/disco: FK nula, sin crear valores vacíos en el catálogo.
        $this->assertNull(Asset::where('numero_serie', 'SN003')->firstOrFail()->procesador_id);

        $this->assertFileExists($reportPath);
    }

    public function test_second_run_reconciles_by_serie_instead_of_duplicating(): void
    {
        $this->artisan('module:seed', ['module' => 'GestionTI']);

        foreach (['run-1', 'run-2'] as $suffix) {
            $exit = Artisan::call('gestionti:importar-historico', [
                '--path' => $this->fixturePath,
                '--report' => $this->reportPath($suffix),
            ]);
            $this->assertSame(Command::SUCCESS, $exit);
        }

        // Re-importar el mismo archivo ya no duplica: se reconcilia por serie.
        $this->assertSame(10, Asset::count());
        $this->assertSame(10, Asset::distinct('codigo')->count('codigo'));
        $this->assertSame(10, AssetCompliance::count());
        $this->assertSame(9, AssetAssignment::count());
        $this->assertSame(9, Empleado::count());
    }

    public function test_import_deduces_tipo_disco_and_treats_na_values_as_empty(): void
    {
        $this->artisan('module:seed', ['module' => 'GestionTI']);

        $conPlaceholders = $this->buildFixtureWorkbook([
            // SN003: disco "NA", RAM "No aplica", SO "Por validar", procesador "N/A".
            6 => ['Y' => 'N/A', 'AA' => 'NA', 'AB' => 'No aplica', 'AC' => 'Por validar'],
        ]);
        $this->extraFiles[] = $conPlaceholders;

        Artisan::call('gestionti:importar-historico', ['--path' => $conPlaceholders, '--report' => $this->reportPath('placeholders')]);

        // "256Gb SSD" dice el tipo → SSD.
        $this->assertSame('SSD', Asset::where('numero_serie', 'SN001')->firstOrFail()->tipoDisco?->nombre);

        // Los rellenos no son un valor: ni en el activo ni como registro del catálogo.
        $sn003 = Asset::where('numero_serie', 'SN003')->firstOrFail();
        $this->assertNull($sn003->procesador_id);
        $this->assertNull($sn003->almacenamiento_id);
        $this->assertNull($sn003->ram_id);
        $this->assertNull($sn003->sistema_operativo_id);
        $this->assertNull($sn003->tipo_disco_id);

        foreach (['procesadores', 'rams', 'almacenamientos', 'sistemas_operativos'] as $tabla) {
            foreach (['N/A', 'NA', 'No aplica', 'Por validar'] as $relleno) {
                $this->assertDatabaseMissing($tabla, ['nombre' => $relleno]);
            }
        }
    }

    public function test_reimport_does_not_overwrite_a_tipo_disco_assigned_by_hand_when_the_text_has_no_type(): void
    {
        $this->artisan('module:seed', ['module' => 'GestionTI']);

        $sinTipo = $this->buildFixtureWorkbook([6 => ['AA' => '500 Gb']]);
        $this->extraFiles[] = $sinTipo;

        Artisan::call('gestionti:importar-historico', ['--path' => $sinTipo, '--report' => $this->reportPath('a')]);

        $asset = Asset::where('numero_serie', 'SN003')->firstOrFail();
        $this->assertNull($asset->tipo_disco_id, '"500 Gb" no dice el tipo: no se adivina.');

        // Se asigna al validar el equipo…
        $mecanico = \Modules\GestionTI\Models\TipoDisco::where('nombre', 'Mecánico (HDD)')->firstOrFail();
        $asset->update(['tipo_disco_id' => $mecanico->id]);

        // …y una reimportación del mismo Excel no lo pisa.
        Artisan::call('gestionti:importar-historico', ['--path' => $sinTipo, '--report' => $this->reportPath('b')]);

        $this->assertSame($mecanico->id, $asset->fresh()->tipo_disco_id);
    }

    public function test_import_reuses_the_canonical_catalog_value_instead_of_recreating_the_excel_variant(): void
    {
        $this->artisan('module:seed', ['module' => 'GestionTI']);

        // Valores canónicos que quedaron tras fusionar duplicados.
        $ram = \Modules\GestionTI\Models\Ram::create(['nombre' => '8 GB']);
        $disco = \Modules\GestionTI\Models\Almacenamiento::create(['nombre' => '256 Gb SSD']);
        $so = \Modules\GestionTI\Models\SistemaOperativo::create(['nombre' => 'W 10']);

        // El Excel (fila SN001) trae las variantes "8Gb", "256Gb SSD" y "W10".
        $libro = $this->buildFixtureWorkbook([4 => ['AB' => '8.00 Gb', 'AA' => '256Gb SSD', 'AC' => 'w10']]);
        $this->extraFiles[] = $libro;

        Artisan::call('gestionti:importar-historico', ['--path' => $libro, '--report' => $this->reportPath('clave')]);

        $asset = Asset::where('numero_serie', 'SN001')->firstOrFail();
        $this->assertSame($ram->id, $asset->ram_id);
        $this->assertSame($disco->id, $asset->almacenamiento_id);
        $this->assertSame($so->id, $asset->sistema_operativo_id);

        // No se recreó ninguna de las variantes del Excel.
        foreach (['8.00 Gb', '8Gb'] as $variante) {
            $this->assertDatabaseMissing('rams', ['nombre' => $variante]);
        }
        $this->assertDatabaseMissing('almacenamientos', ['nombre' => '256Gb SSD']);
        $this->assertDatabaseMissing('sistemas_operativos', ['nombre' => 'w10']);
    }

    public function test_import_creates_new_spec_values_with_the_uniform_name_and_reuses_unnormalized_ones(): void
    {
        $this->artisan('module:seed', ['module' => 'GestionTI']);

        // Un valor que quedó con el formato feo de una importación anterior (aún sin normalizar).
        $ramFea = \Modules\GestionTI\Models\Ram::create(['nombre' => '4.00 Gb']);

        $libro = $this->buildFixtureWorkbook([
            4 => ['AB' => '8.00 Gb', 'AA' => '250 Gb (SSD)', 'AC' => 'W 11'],
            6 => ['AB' => '4 GB', 'AA' => '500 Gb', 'AC' => 'W11'],
        ]);
        $this->extraFiles[] = $libro;

        Artisan::call('gestionti:importar-historico', ['--path' => $libro, '--report' => $this->reportPath('formato')]);

        // Los valores nuevos se crean con el nombre uniforme…
        $this->assertDatabaseHas('rams', ['nombre' => '8 GB']);
        $this->assertDatabaseHas('almacenamientos', ['nombre' => '250 GB SSD']);
        $this->assertDatabaseHas('almacenamientos', ['nombre' => '500 GB']);
        $this->assertDatabaseHas('sistemas_operativos', ['nombre' => 'W11']);
        $this->assertDatabaseMissing('rams', ['nombre' => '8.00 Gb']);
        $this->assertDatabaseMissing('almacenamientos', ['nombre' => '250 Gb (SSD)']);
        $this->assertDatabaseMissing('sistemas_operativos', ['nombre' => 'W 11']);
        // …y "W 11" y "W11" del Excel son el mismo registro.
        $this->assertSame(1, \Modules\GestionTI\Models\SistemaOperativo::where('nombre', 'W11')->count());

        // El valor feo previo se reutiliza (no se crea "4 GB" aparte).
        $this->assertSame($ramFea->id, Asset::where('numero_serie', 'SN003')->firstOrFail()->ram_id);
        $this->assertDatabaseMissing('rams', ['nombre' => '4 GB']);
    }

    public function test_reimport_respects_the_technical_sheet_of_assets_validated_physically(): void
    {
        $this->artisan('module:seed', ['module' => 'GestionTI']);

        Artisan::call('gestionti:importar-historico', ['--path' => $this->fixturePath, '--report' => $this->reportPath('v1')]);

        // SN001 se valida en el portal con datos distintos a los del Excel; SN003 no se valida.
        $validado = Asset::where('numero_serie', 'SN001')->firstOrFail();
        $ramPortal = \Modules\GestionTI\Models\Ram::create(['nombre' => '32 GB']);
        $validado->update([
            'ram_id' => $ramPortal->id,
            'procesador_id' => null,
            'validacion_fisica_at' => now(),
        ]);
        $sinValidar = Asset::where('numero_serie', 'SN003')->firstOrFail();

        // El Excel cambia: nueva RAM / procesador / hostname para ambos equipos.
        $libro = $this->buildFixtureWorkbook([
            4 => ['AB' => '4 GB', 'Y' => 'i9', 'V' => 'HOST-NUEVO-1'],
            6 => ['AB' => '4 GB', 'Y' => 'i9', 'V' => 'HOST-NUEVO-3'],
        ]);
        $this->extraFiles[] = $libro;

        Artisan::call('gestionti:importar-historico', ['--path' => $libro, '--report' => $this->reportPath('v2')]);

        $validado->refresh();
        $sinValidar->refresh();

        // Validado: la ficha técnica capturada en el portal NO se pisa…
        $this->assertSame($ramPortal->id, $validado->ram_id);
        $this->assertNull($validado->procesador_id);
        // …pero el resto de la fila (hostname) sí se actualiza.
        $this->assertSame('HOST-NUEVO-1', $validado->especificaciones['hostname']);

        // Sin validar: se actualiza como siempre desde el Excel.
        $this->assertSame('4 GB', $sinValidar->ram?->nombre);
        $this->assertSame('i9', $sinValidar->procesador?->nombre);
        $this->assertSame('HOST-NUEVO-3', $sinValidar->especificaciones['hostname']);
    }

    public function test_reimport_does_not_overwrite_fecha_validacion_and_validado_por_once_the_portal_logged_a_change(): void
    {
        $this->artisan('module:seed', ['module' => 'GestionTI']);

        Artisan::call('gestionti:importar-historico', ['--path' => $this->fixturePath, '--report' => $this->reportPath('p1')]);

        $sn001 = Asset::where('numero_serie', 'SN001')->firstOrFail();
        $sn003 = Asset::where('numero_serie', 'SN003')->firstOrFail();
        $this->assertNotNull($sn001->compliance->validado_por_id, 'El Excel trae "Validado por" para SN001.');
        $validadorExcel = $sn001->compliance->validado_por_id;

        // Un usuario cambia SN001 desde "Validación de Activos": queda como último que lo actualizó.
        $usuario = \App\Models\User::factory()->create(['is_active' => true, 'name' => 'Validador Portal']);
        \Modules\GestionTI\Models\Validador::create(['nombre' => 'Validador Portal', 'user_id' => $usuario->id, 'activo' => true]);
        app(\Modules\GestionTI\Support\Validacion\RegistradorValidacion::class)->registrar(
            $sn001,
            ['ram_id' => \Modules\GestionTI\Models\Ram::create(['nombre' => '64 GB'])->id],
            \Modules\GestionTI\Support\Validacion\RegistradorValidacion::ACCION_CAPTURA,
            false,
            $usuario
        );
        $validadorPortal = \Modules\GestionTI\Models\Validador::where('user_id', $usuario->id)->value('id');
        $this->assertNotSame($validadorExcel, $validadorPortal);

        // El Excel cambia "Validado por" y la fecha de ambos equipos.
        $libro = $this->buildFixtureWorkbook([
            4 => ['AH' => 'XYZ', 'AG' => 45500],
            6 => ['AH' => 'XYZ', 'AG' => 45500],
        ]);
        $this->extraFiles[] = $libro;

        Artisan::call('gestionti:importar-historico', ['--path' => $libro, '--report' => $this->reportPath('p2')]);

        // SN001 (tocado en el portal): conserva al último que lo actualizó.
        $this->assertSame($validadorPortal, $sn001->fresh()->compliance->validado_por_id);
        $this->assertSame(\App\Support\HoraLocal::hoy()->toDateString(), \Illuminate\Support\Carbon::parse($sn001->fresh()->compliance->fecha_validacion)->toDateString());

        // SN003 (sin tocar): sigue el Excel de siempre.
        $this->assertSame('XYZ', $sn003->fresh()->compliance->validadoPor->nombre);
    }

    public function test_changed_employee_closes_previous_assignment_and_opens_a_new_one(): void
    {
        $this->artisan('module:seed', ['module' => 'GestionTI']);

        Artisan::call('gestionti:importar-historico', ['--path' => $this->fixturePath, '--report' => $this->reportPath('a')]);

        // SN001 ahora es de Maria Lopez (1002) en vez de Juan Perez (1001).
        $moved = $this->buildFixtureWorkbook([4 => ['A' => 1002, 'B' => 'Maria Lopez']]);
        $this->extraFiles[] = $moved;

        Artisan::call('gestionti:importar-historico', ['--path' => $moved, '--report' => $this->reportPath('b')]);

        $asset = Asset::where('numero_serie', 'SN001')->firstOrFail();
        $this->assertSame(2, AssetAssignment::where('asset_id', $asset->id)->count());
        $this->assertSame(1, AssetAssignment::where('asset_id', $asset->id)->whereNull('fecha_devolucion')->count());

        $vigente = AssetAssignment::where('asset_id', $asset->id)->whereNull('fecha_devolucion')->firstOrFail();
        $this->assertSame('1002', $vigente->empleado->numero_empleado);
        $this->assertSame(10, Asset::count());
    }

    public function test_asset_that_entered_through_the_portal_is_not_touched_or_duplicated(): void
    {
        $this->artisan('module:seed', ['module' => 'GestionTI']);

        $portal = Asset::create([
            'codigo' => 'KOS-LAPTOP-009001',
            'tipo_equipo_id' => TipoEquipo::create(['nombre' => 'Laptop', 'en_alcance' => true])->id,
            'numero_serie' => ' sn001 ',
            'origen_tipo' => 'compra',
            'estatus_id' => EstatusActivo::where('codigo', 'en_stock')->value('id'),
        ]);

        Artisan::call('gestionti:importar-historico', ['--path' => $this->fixturePath, '--report' => $this->reportPath('portal')]);

        // 9 activos del Excel + el de Recepción; SN001 no se duplica ni se pisa.
        $this->assertSame(10, Asset::count());
        $this->assertSame(1, Asset::whereRaw("UPPER(REPLACE(numero_serie, ' ', '')) = 'SN001'")->count());
        $this->assertNull($portal->fresh()->marca_id);
        $this->assertSame('compra', $portal->fresh()->origen_tipo);
        $this->assertSame(0, AssetAssignment::where('asset_id', $portal->id)->count());
    }

    public function test_historic_asset_with_portal_assignment_is_not_overwritten(): void
    {
        $this->artisan('module:seed', ['module' => 'GestionTI']);

        Artisan::call('gestionti:importar-historico', ['--path' => $this->fixturePath, '--report' => $this->reportPath('h1')]);

        $asset = Asset::where('numero_serie', 'SN005')->firstOrFail();
        $asignacion = AssetAssignment::where('asset_id', $asset->id)->firstOrFail();
        $asignacion->update(['registrado_por_user_id' => User::factory()->create()->id]);

        $moved = $this->buildFixtureWorkbook([8 => ['A' => 1002, 'B' => 'Maria Lopez']]);
        $this->extraFiles[] = $moved;

        Artisan::call('gestionti:importar-historico', ['--path' => $moved, '--report' => $this->reportPath('h2')]);

        $this->assertSame(1, AssetAssignment::where('asset_id', $asset->id)->count());
        $this->assertSame('1003', $asignacion->fresh()->empleado->numero_empleado);
    }

    public function test_sic_folio_is_saved_only_when_it_exists_as_ebs_requisition(): void
    {
        $this->artisan('module:seed', ['module' => 'GestionTI']);

        EbsRequisition::create(['requisition_header_id' => 9100001, 'code' => '5517', 'status' => 'APPROVED']);

        $file = $this->buildFixtureWorkbook([
            4 => ['AF' => 'SIC 4000 | SIC 5517 | REMISION JI440'],
            5 => ['AF' => 'SIC 9999'],
        ]);
        $this->extraFiles[] = $file;

        Artisan::call('gestionti:importar-historico', ['--path' => $file, '--report' => $this->reportPath('sic')]);

        $conFolio = AssetAssignment::whereHas('asset', fn ($q) => $q->where('numero_serie', 'SN001'))->firstOrFail();
        $this->assertSame('5517', $conFolio->sic_folio);
        $this->assertNull($conFolio->ebs_requisition_id);
        $this->assertSame(AssetAssignment::COBERTURA_POR_LIGAR, $conFolio->estadoCobertura());

        $sinEbs = AssetAssignment::whereHas('asset', fn ($q) => $q->where('numero_serie', 'SN002'))->firstOrFail();
        $this->assertNull($sinEbs->sic_folio);
        $this->assertSame(AssetAssignment::COBERTURA_SIN_DATO, $sinEbs->estadoCobertura());

        // La nota original se conserva siempre.
        $this->assertSame('SIC 9999', Asset::where('numero_serie', 'SN002')->value('nota_adquisicion_original'));
    }

    public function test_stock_sheet_creates_only_equipment_missing_from_activos_and_database(): void
    {
        $this->artisan('module:seed', ['module' => 'GestionTI']);

        $file = $this->buildFixtureWorkbook([], [], [
            ['tipo' => 'Laptop', 'marca' => 'Lenovo', 'modelo' => 'ThinkBook 14', 'serie' => 'sn001', 'nota' => 'ya esta en Activos'],
            ['tipo' => 'Desktop', 'marca' => 'Lenovo', 'modelo' => 'ThinkCentre', 'serie' => 'STK-001', 'nota' => 'REMISION JI615'],
            ['tipo' => 'Laptop', 'marca' => 'Lenovo', 'modelo' => 'ThinkBook 14', 'serie' => 'STK-002', 'nota' => 'REMISION JI460'],
        ]);
        $this->extraFiles[] = $file;

        Artisan::call('gestionti:importar-historico', ['--path' => $file, '--report' => $this->reportPath('stock')]);

        $this->assertSame(12, Asset::count()); // 10 de Activos + 2 de stock
        $desktop = Asset::where('numero_serie', 'STK-001')->firstOrFail();
        $this->assertSame('en_stock', $desktop->estatus->codigo);
        $this->assertSame('PC de Escritorio', $desktop->tipoEquipo->nombre, 'La grafía "Desktop" de las hojas Stock debe homologarse.');
        $this->assertSame('REMISION JI615', $desktop->nota_adquisicion_original);
        $this->assertSame(0, AssetAssignment::where('asset_id', $desktop->id)->count());
        $this->assertSame(1, Asset::whereRaw("UPPER(numero_serie) = 'SN001'")->count());

        // Segunda corrida: el stock tampoco se duplica.
        Artisan::call('gestionti:importar-historico', ['--path' => $file, '--report' => $this->reportPath('stock2')]);
        $this->assertSame(12, Asset::count());
    }

    public function test_empty_or_unknown_status_becomes_sin_estatus_and_dry_run_creates_no_status(): void
    {
        $this->artisan('module:seed', ['module' => 'GestionTI']);

        $file = $this->buildFixtureWorkbook([], [
            15 => ['A' => 7001, 'B' => 'Uno Vacio', 'P' => 'Portátil', 'Q' => 'Dell', 'R' => 'Latitude 5420', 'S' => 'SN-ST1', 'AP' => ''],
            16 => ['A' => 7002, 'B' => 'Dos Pend', 'P' => 'Portátil', 'Q' => 'Dell', 'R' => 'Latitude 5420', 'S' => 'SN-ST2', 'AP' => 'Pendiente por analisis'],
            17 => ['A' => 7003, 'B' => 'Tres NoLoc', 'P' => 'Portátil', 'Q' => 'Dell', 'R' => 'Latitude 5420', 'S' => 'SN-ST3', 'AP' => 'NO localizado'],
            18 => ['A' => 7004, 'B' => 'Cuatro Pres', 'P' => 'Portátil', 'Q' => 'Dell', 'R' => 'Latitude 5420', 'S' => 'SN-ST4', 'AP' => 'prestamo'],
        ]);
        $this->extraFiles[] = $file;

        // Dry-run: no debe dejar ni activos ni estatus nuevos en el catálogo.
        Artisan::call('gestionti:importar-historico', ['--path' => $file, '--dry-run' => true, '--report' => $this->reportPath('st-dry')]);
        $this->assertSame(0, Asset::count());
        $this->assertFalse(EstatusActivo::whereIn('codigo', ['prestamo', 'sin_estatus'])->exists());

        Artisan::call('gestionti:importar-historico', ['--path' => $file, '--report' => $this->reportPath('st-real')]);

        foreach (['SN-ST1', 'SN-ST2', 'SN-ST3'] as $serie) {
            $this->assertSame('sin_estatus', Asset::where('numero_serie', $serie)->firstOrFail()->estatus->codigo);
        }
        $this->assertSame('prestamo', Asset::where('numero_serie', 'SN-ST4')->firstOrFail()->estatus->codigo);
        $this->assertSame(1, EstatusActivo::where('codigo', 'sin_estatus')->count());
        $this->assertSame('Sin estatus', EstatusActivo::where('codigo', 'sin_estatus')->value('nombre'));
    }

    public function test_stock_equipment_already_in_pendientes_sheet_is_not_created(): void
    {
        $this->artisan('module:seed', ['module' => 'GestionTI']);

        $file = $this->buildFixtureWorkbook([], [], [
            ['tipo' => 'Laptop', 'marca' => 'Lenovo', 'modelo' => 'ThinkBook 14', 'serie' => 'STK-PEND', 'nota' => 'REMISION JI1'],
            ['tipo' => 'Laptop', 'marca' => 'Lenovo', 'modelo' => 'ThinkBook 14', 'serie' => 'STK-LIBRE', 'nota' => 'REMISION JI2'],
        ], ['stk-pend ']);
        $this->extraFiles[] = $file;

        Artisan::call('gestionti:importar-historico', ['--path' => $file, '--report' => $this->reportPath('stock-pend')]);

        $this->assertFalse(Asset::where('numero_serie', 'STK-PEND')->exists());
        $this->assertTrue(Asset::where('numero_serie', 'STK-LIBRE')->exists());
        $this->assertSame(11, Asset::count()); // 10 de Activos + 1 de stock
    }

    public function test_monitors_in_otros_activos_are_imported_and_the_rest_of_that_sheet_is_not(): void
    {
        $this->artisan('module:seed', ['module' => 'GestionTI']);

        $file = $this->buildFixtureWorkbook([], [], [], [], [
            ['A' => 8001, 'B' => 'Ana Lara', 'P' => 'MONITOR', 'Q' => 'LG', 'R' => '24ML600', 'S' => 'SN-MON-1'],
            ['A' => 8002, 'B' => 'Beto Ríos', 'P' => 'Pantalla', 'Q' => 'Samsung', 'R' => 'S24', 'S' => 'SN-MON-2'],
            ['A' => 8003, 'B' => 'Cata Pino', 'P' => 'PDA', 'Q' => 'Zebra', 'R' => 'TC21', 'S' => 'SN-PDA-1'],
            ['A' => 8004, 'B' => 'Dani Vela', 'P' => 'Báscula', 'Q' => 'Dibal', 'R' => 'BB-100', 'S' => 'SN-BAS-1'],
        ]);
        $this->extraFiles[] = $file;

        $report = $this->reportPath('otros');
        Artisan::call('gestionti:importar-historico', ['--path' => $file, '--report' => $report]);

        foreach (['SN-MON-1', 'SN-MON-2'] as $serie) {
            $asset = Asset::where('numero_serie', $serie)->firstOrFail();
            $this->assertSame('Monitor', $asset->tipoEquipo->nombre);
            $this->assertTrue((bool) $asset->tipoEquipo->en_alcance);
            $this->assertSame(1, AssetAssignment::where('asset_id', $asset->id)->count());
        }

        $this->assertFalse(Asset::whereIn('numero_serie', ['SN-PDA-1', 'SN-BAS-1'])->exists());
        $this->assertSame(12, Asset::count()); // 10 de Activos + 2 monitores

        // Segunda corrida: reconcilia, no duplica.
        Artisan::call('gestionti:importar-historico', ['--path' => $file, '--report' => $this->reportPath('otros2')]);
        $this->assertSame(12, Asset::count());
    }

    public function test_homologation_wins_over_tipos_left_by_an_earlier_import(): void
    {
        $this->artisan('module:seed', ['module' => 'GestionTI']);

        // Catálogo como el de una base que ya importó el Excel viejo.
        TipoEquipo::create(['nombre' => 'MONITOR', 'en_alcance' => false]);
        $variante = TipoEquipo::create(['nombre' => 'Prtátil', 'en_alcance' => false]);

        $file = $this->buildFixtureWorkbook([], [
            15 => ['A' => 9101, 'B' => 'Rosa Gil', 'P' => 'Prtátil', 'Q' => 'Dell', 'R' => 'Latitude 5420', 'S' => 'SN-OLD1', 'AP' => 'Asignado'],
            16 => ['A' => 9102, 'B' => 'Eva Soto', 'P' => 'MONITOR', 'Q' => 'LG', 'R' => '24ML600', 'S' => 'SN-OLD2', 'AP' => 'Asignado'],
        ]);
        $this->extraFiles[] = $file;

        Artisan::call('gestionti:importar-historico', ['--path' => $file, '--report' => $this->reportPath('old-tipos')]);

        $laptop = Asset::where('numero_serie', 'SN-OLD1')->firstOrFail()->tipoEquipo;
        $this->assertSame('Laptop', $laptop->nombre);
        $this->assertNotSame($variante->id, $laptop->id, 'La grafía vieja no debe ganarle a la homologación.');

        $monitor = Asset::where('numero_serie', 'SN-OLD2')->firstOrFail()->tipoEquipo;
        // (En MySQL la comparación no distingue mayúsculas y reutiliza/renombra el "MONITOR"
        // viejo; SQLite de las pruebas sí las distingue y crea uno nuevo: ambos quedan correctos.)
        $this->assertSame('Monitor', $monitor->fresh()->nombre);
        $this->assertTrue((bool) $monitor->fresh()->en_alcance);
        $this->assertNotSame($variante->id, $monitor->id);
    }

    /** Dos filas con el mismo director escrito de formas distintas + un jefe que no tiene activo propio. */
    private function filasConDirectoresConVariantes(): array
    {
        return [
            15 => ['A' => 6001, 'B' => 'Ana Uno', 'N' => 'Zagorin Dabaah Isaac', 'G' => 'Dir Falso Uno', 'P' => 'Portátil', 'Q' => 'Dell', 'R' => 'L1', 'S' => 'SN-D1', 'AP' => 'Asignado'],
            16 => ['A' => 6002, 'B' => 'Beto Dos', 'N' => 'Zagorin Dabbah Issac', 'O' => 'ZAGORIN DABBAH ISSAC', 'P' => 'Portátil', 'Q' => 'Dell', 'R' => 'L1', 'S' => 'SN-D2', 'AP' => 'Asignado'],
        ];
    }

    public function test_directivos_sheet_creates_provisional_numbers_and_resolves_name_variants(): void
    {
        $this->artisan('module:seed', ['module' => 'GestionTI']);

        $file = $this->buildFixtureWorkbook([], $this->filasConDirectoresConVariantes(), [], [], [], [
            ['Isaac Zagorin Dabbah', 'Director', '', 'Zagorin Dabaah Isaac | Zagorin Dabbah Issac', 'Director General', 'Dirección', '', 'isaac@empresauno.mx'],
        ]);
        $this->extraFiles[] = $file;

        $report = $this->reportPath('directivos');
        Artisan::call('gestionti:importar-historico', ['--path' => $file, '--report' => $report]);

        $isaac = Empleado::where('nombre', 'Isaac Zagorin Dabbah')->firstOrFail();
        $this->assertSame('999001', $isaac->numero_empleado);
        $this->assertTrue($isaac->esProvisional());
        $this->assertSame(Empleado::NIVEL_DIRECTOR, $isaac->nivel_jerarquico);
        $this->assertSame('Director General', $isaac->puesto?->nombre);
        $this->assertSame('isaac@empresauno.mx', $isaac->correo);

        // Las dos grafías del Excel resuelven a la misma persona: no se crean fantasmas.
        $this->assertSame(1, Empleado::where('nombre', 'like', '%Zagorin%')->count());
        $this->assertSame($isaac->id, Empleado::where('numero_empleado', '6001')->value('director_id'));
        $this->assertSame($isaac->id, Empleado::where('numero_empleado', '6002')->value('director_id'));
        // La fila 16 lo cita como director ejecutivo con otra grafía de mayúsculas: el nivel fijado por la hoja no se pisa.
        $this->assertSame($isaac->id, Empleado::where('numero_empleado', '6002')->value('director_ejecutivo_id'));
        $this->assertSame(Empleado::NIVEL_DIRECTOR, $isaac->fresh()->nivel_jerarquico);

        $sheet = IOFactory::load($report)->getSheetByName('Directivos creados');
        $this->assertSame('999001', (string) $sheet->getCell('B2')->getValue());

        // Segunda corrida: ni duplica ni cambia el número provisional.
        $total = Empleado::count();
        Artisan::call('gestionti:importar-historico', ['--path' => $file, '--report' => $this->reportPath('directivos2')]);
        $this->assertSame($total, Empleado::count());
        $this->assertSame('999001', $isaac->fresh()->numero_empleado);
    }

    public function test_directivos_sheet_updates_existing_employee_ignoring_accents_and_asks_to_disambiguate(): void
    {
        $this->artisan('module:seed', ['module' => 'GestionTI']);

        $file = $this->buildFixtureWorkbook([], [], [], [], [], [
            ['MARÍA LÓPEZ', 'Director Ejecutivo', '', '', '', '', '', ''],
            ['Pedro Ruiz', 'Director', '', '', '', '', '', ''],
            ['Pedro Ruiz', 'Director', '2001', '', '', '', '', ''],
            ['Quien Sea', 'Capitán', '', '', '', '', '', ''],
        ]);
        $this->extraFiles[] = $file;

        $report = $this->reportPath('directivos-exist');
        Artisan::call('gestionti:importar-historico', ['--path' => $file, '--report' => $report]);

        // "María López" ya existe (1002, "Maria Lopez"): solo recibe el nivel, no se crea otra persona.
        $maria = Empleado::where('numero_empleado', '1002')->firstOrFail();
        $this->assertSame(Empleado::NIVEL_DIRECTOR_EJECUTIVO, $maria->nivel_jerarquico);
        $this->assertSame(1, Empleado::whereRaw("LOWER(nombre) LIKE '%lopez%'")->count());

        // "Pedro Ruiz" sin número es ambiguo (2001 y 2002); con número 2001 se aplica a ese.
        $this->assertSame(Empleado::NIVEL_DIRECTOR, Empleado::where('numero_empleado', '2001')->value('nivel_jerarquico'));
        $this->assertNull(Empleado::where('numero_empleado', '2002')->value('nivel_jerarquico'));
        $this->assertSame(0, Empleado::where('numero_empleado', '>=', '999000')->count());

        $avisos = IOFactory::load($report)->getSheetByName('Directivos con avisos');
        $textos = [];
        for ($row = 2; $row <= $avisos->getHighestRow(); $row++) {
            $textos[] = (string) $avisos->getCell('C'.$row)->getValue();
        }
        $this->assertCount(2, $textos);
        $this->assertStringContainsString('Ambiguo', $textos[0]);
        $this->assertStringContainsString('Nivel no reconocido', $textos[1]);
    }

    public function test_levels_are_derived_from_the_hierarchy_without_overwriting_existing_levels(): void
    {
        $this->artisan('module:seed', ['module' => 'GestionTI']);

        Artisan::call('gestionti:importar-historico', ['--path' => $this->fixturePath, '--report' => $this->reportPath('niv1')]);

        // Juan Perez (1001) tiene de jefe a Maria Lopez (1002): queda como jefe/gerente sin que nadie lo capture.
        $maria = Empleado::where('numero_empleado', '1002')->firstOrFail();
        $this->assertSame(Empleado::NIVEL_JEFE_GERENTE, $maria->nivel_jerarquico);

        // Un nivel capturado a mano no se pisa al reimportar.
        $maria->update(['nivel_jerarquico' => Empleado::NIVEL_DIRECTOR]);
        Artisan::call('gestionti:importar-historico', ['--path' => $this->fixturePath, '--report' => $this->reportPath('niv2')]);
        $this->assertSame(Empleado::NIVEL_DIRECTOR, $maria->fresh()->nivel_jerarquico);
    }

    public function test_provisional_number_is_replaced_by_the_real_one_keeping_the_same_record(): void
    {
        $this->artisan('module:seed', ['module' => 'GestionTI']);

        $primero = $this->buildFixtureWorkbook([], [], [], [], [], [
            ['Carlos Director', 'Director', '', '', '', '', '', ''],
        ]);
        $this->extraFiles[] = $primero;
        Artisan::call('gestionti:importar-historico', ['--path' => $primero, '--report' => $this->reportPath('prom1')]);

        $provisional = Empleado::where('nombre', 'Carlos Director')->firstOrFail();
        $this->assertSame('999001', $provisional->numero_empleado);

        // Luego llega con número real en la hoja de activos (y se le asigna un equipo).
        $segundo = $this->buildFixtureWorkbook([], [
            15 => ['A' => 5555, 'B' => 'CARLOS DIRECTOR', 'P' => 'Portátil', 'Q' => 'Dell', 'R' => 'L1', 'S' => 'SN-CD', 'AP' => 'Asignado'],
        ], [], [], [], [
            ['Carlos Director', 'Director', '', '', '', '', '', ''],
        ]);
        $this->extraFiles[] = $segundo;

        $report = $this->reportPath('prom2');
        Artisan::call('gestionti:importar-historico', ['--path' => $segundo, '--report' => $report]);

        $this->assertSame(1, Empleado::whereRaw("LOWER(nombre) = 'carlos director'")->count());
        $real = Empleado::where('numero_empleado', '5555')->firstOrFail();
        $this->assertSame($provisional->id, $real->id, 'Debe ser el mismo registro: se cambia el número, no se duplica la persona.');
        $this->assertSame(Empleado::NIVEL_DIRECTOR, $real->nivel_jerarquico);
        $this->assertSame(1, AssetAssignment::where('empleado_id', $real->id)->count());
        $this->assertFalse(Empleado::where('numero_empleado', '999001')->exists());

        $sheet = IOFactory::load($report)->getSheetByName('Numeros provisionales');
        $this->assertSame('999001', (string) $sheet->getCell('B2')->getValue());
        $this->assertSame('5555', (string) $sheet->getCell('C2')->getValue());
    }

    public function test_tipo_variants_are_homologated_and_nbsp_is_stripped(): void
    {
        $this->artisan('module:seed', ['module' => 'GestionTI']);

        $nbsp = "\u{00A0}";
        $file = $this->buildFixtureWorkbook([], [
            15 => ['A' => '9001'.$nbsp, 'B' => 'Rosa Gil', 'P' => 'Prtátil', 'Q' => 'Dell', 'R' => 'Latitude 5420', 'S' => 'SN-V1', 'AP' => 'Asignado'],
            16 => ['A' => 9002, 'B' => 'Luis Mora', 'P' => 'sobremesa', 'Q' => 'HP', 'R' => 'ProDesk 400', 'S' => 'SN-V2'.$nbsp, 'AP' => 'Asignado'],
            17 => ['A' => 9003, 'B' => 'Eva Soto', 'P' => 'MONITOR', 'Q' => 'LG', 'R' => '24ML600', 'S' => 'SN-V3', 'AP' => 'Asignado'],
        ]);
        $this->extraFiles[] = $file;

        $report = $this->reportPath('variantes');
        Artisan::call('gestionti:importar-historico', ['--path' => $file, '--report' => $report]);

        $this->assertSame('Laptop', Asset::where('numero_serie', 'SN-V1')->firstOrFail()->tipoEquipo->nombre);
        $this->assertSame('PC de Escritorio', Asset::where('numero_serie', 'SN-V2')->firstOrFail()->tipoEquipo->nombre);
        $monitor = Asset::where('numero_serie', 'SN-V3')->firstOrFail()->tipoEquipo;
        $this->assertSame('Monitor', $monitor->nombre);
        $this->assertTrue((bool) $monitor->en_alcance);
        $this->assertFalse(TipoEquipo::whereIn('nombre', ['Prtátil', 'sobremesa', 'MONITOR'])->exists());

        // El NBSP de la columna A no deja un "empleado" con número raro ni lo marca como no numérico.
        $this->assertTrue(Empleado::where('numero_empleado', '9001')->exists());
        $this->assertSame(0, Empleado::where('numero_empleado', '9001'.$nbsp)->count());
        $this->assertSame(1, Asset::where('numero_serie', 'SN-V2')->count());
    }

    public function test_non_numeric_employee_values_are_reported_for_cleanup(): void
    {
        $this->artisan('module:seed', ['module' => 'GestionTI']);

        $file = $this->buildFixtureWorkbook([], [
            15 => ['A' => 'Pendiente', 'B' => 'Equipo en revision', 'P' => 'Portátil', 'Q' => 'Dell', 'R' => 'Latitude 5420', 'S' => 'SN-PEND', 'AP' => 'Asignado'],
            16 => ['A' => 'Becario', 'B' => 'Ana Becaria', 'C' => 'ana@empresauno.mx', 'P' => 'Portátil', 'Q' => 'Dell', 'R' => 'Latitude 5420', 'S' => 'SN-BEC', 'AP' => 'Asignado'],
        ]);
        $this->extraFiles[] = $file;

        $report = $this->reportPath('no-numerico');
        Artisan::call('gestionti:importar-historico', ['--path' => $file, '--report' => $report]);

        $sheet = IOFactory::load($report)->getSheetByName('Empleado sin numero real');
        $this->assertNotFalse($sheet);

        $porValor = [];
        for ($row = 2; $row <= $sheet->getHighestRow(); $row++) {
            $porValor[(string) $sheet->getCell('B'.$row)->getValue()] = (string) $sheet->getCell('C'.$row)->getValue();
        }

        $this->assertSame('estado del equipo', $porValor['Pendiente']);
        $this->assertStringStartsWith('revisar', $porValor['Becario']);
    }

    public function test_dry_run_against_real_historical_file_if_present(): void
    {
        $realPath = storage_path('app/imports/Inventario_20210622.xlsx');

        if (! is_file($realPath)) {
            $this->markTestSkipped('storage/app/imports/Inventario.xlsx no está presente en este entorno (gitignored) — se omite el smoke test contra el archivo real.');
        }

        $this->artisan('module:seed', ['module' => 'GestionTI']);

        $reportPath = $this->reportPath('real-file-smoke');

        $exitCode = Artisan::call('gestionti:importar-historico', [
            '--path' => $realPath,
            '--dry-run' => true,
            '--report' => $reportPath,
        ]);

        $this->assertSame(Command::SUCCESS, $exitCode);
        $this->assertFileExists($reportPath);

        // Solo smoke test — no se afirman conteos exactos contra datos reales,
        // solo que la transacción se revirtió correctamente.
        $this->assertSame(0, Asset::count());
        $this->assertSame(0, Empleado::count());
    }

    /**
     * Construye un .xlsx sintético con el mismo layout de columnas que el
     * Excel histórico real (hoja "Activos", encabezados en la fila 3, datos
     * desde la fila 4), cubriendo los escenarios descritos en la tarea.
     */
    private function buildFixtureWorkbook(array $overrides = [], array $extraRows = [], array $stockRows = [], array $pendientesSeries = [], array $otrosRows = [], array $directivos = []): string
    {
        $spreadsheet = new Spreadsheet();
        $sheet = $spreadsheet->getActiveSheet();
        $sheet->setTitle('Activos');

        $headers = [
            'A' => 'Empleado', 'B' => 'Nombre Completo', 'C' => 'Correo', 'D' => 'Puesto',
            'F' => 'Area', 'G' => 'Jefe inmediato o Gerente', 'H' => 'Ubicación', 'J' => 'Unidad de Negocio',
            'K' => 'Nombre Completo de la empresa', 'L' => 'Empresa', 'N' => 'Director', 'O' => 'Director Ejecutivo',
            'P' => 'Tipo', 'Q' => 'Marca', 'R' => 'Modelo', 'S' => 'Serie', 'T' => 'Equipo en dominio',
            'U' => 'Usuario de dominio', 'V' => 'Hostname', 'W' => 'WIFI', 'X' => 'Ethernet', 'Y' => 'Procesador',
            'Z' => 'Generacion', 'AA' => 'Disco Duro', 'AB' => 'RAM', 'AC' => 'S.O.', 'AD' => 'Adquisición',
            'AF' => 'Nota Adquisicion', 'AG' => 'Fecha de Validación', 'AH' => 'Validado por', 'AJ' => 'Proveedor',
            'AK' => 'Propiedad', 'AL' => 'Costo Unitario', 'AM' => 'CrowdStrike', 'AN' => '1° Licencia',
            'AO' => '2° licencia', 'AP' => 'Estatus', 'AR' => 'Observaciones', 'AS' => 'Activación BitLocker',
            'AT' => 'Mtto. Preventivo',
        ];

        foreach ($headers as $col => $label) {
            $sheet->setCellValue($col.'3', $label);
        }

        $common = [
            'D' => 'Analista', 'F' => 'TI', 'H' => 'CDMX', 'J' => 'Corporativo',
            'K' => 'Empresa Uno SA de CV', 'L' => 'Empresa Uno', 'AP' => 'Asignado',
        ];

        // Nota: el override de cada fila va PRIMERO en la unión de arrays
        // (`fila + $common`, no `$common + fila`) porque el operador `+` de
        // PHP conserva el valor del arreglo IZQUIERDO cuando una clave se
        // repite en ambos — si $common fuera primero, su 'AP' => 'Asignado'
        // ganaría siempre y silenciaría el override de Estatus de la fila 10.
        $rows = [
            // Fila limpia, "feliz".
            4 => [
                'A' => 1001, 'B' => 'Juan Perez', 'C' => 'juan@empresauno.mx',
                'G' => 'Maria Lopez',
                'P' => 'Portátil', 'Q' => 'Dell', 'R' => 'Latitude 5420', 'S' => 'SN001',
                'T' => 'SI', 'U' => 'jperez', 'V' => 'HOST001', 'W' => 'AA:BB:CC', 'X' => 'DD:EE:FF',
                'Y' => 'i5', 'Z' => '10', 'AA' => '256Gb SSD', 'AB' => '8Gb', 'AC' => 'W10',
                'AD' => 44382, 'AF' => 'Compra normal', 'AG' => 45000, 'AH' => 'ABC',
                'AJ' => 'Proveedor Uno', 'AK' => 'Landit', 'AL' => 15000, 'AM' => 'Si',
                'AN' => 'Office 365 E3', 'AS' => 'SI', 'AT' => 45100,
            ] + $common,
            // Tipo fuera de alcance (homologación "cualquier otro valor").
            5 => [
                'A' => 1002, 'B' => 'Maria Lopez',
                'P' => 'Báscula', 'Q' => 'Dibal', 'R' => 'BB-100', 'S' => 'SN002',
                'AC' => 'NA', 'AM' => 'No',
            ] + $common,
            // Candidato 1 de nombre ambiguo.
            6 => [
                'A' => 2001, 'B' => 'Pedro Ruiz',
                'P' => 'Sobremesa', 'Q' => 'HP', 'R' => 'ProDesk 400', 'S' => 'SN003', 'AC' => 'W10',
            ] + $common,
            // Candidato 2 de nombre ambiguo (mismo nombre, otro número de empleado).
            7 => [
                'A' => 2002, 'B' => 'Pedro Ruiz',
                'P' => 'Sobremesa', 'Q' => 'HP', 'R' => 'ProDesk 600', 'S' => 'SN004', 'AC' => 'W10',
            ] + $common,
            // Jefe inmediato ambiguo ("Pedro Ruiz" matchea 2001 y 2002).
            8 => [
                'A' => 1003, 'B' => 'Laura Sanchez', 'G' => 'Pedro Ruiz',
                'P' => 'Monitor', 'Q' => 'LG', 'R' => '24ML600', 'S' => 'SN005', 'AC' => 'NA',
            ] + $common,
            // Costo "#N/A" literal.
            9 => [
                'A' => 1004, 'B' => 'Carlos Vega',
                'P' => 'Portátil', 'Q' => 'Lenovo', 'R' => 'ThinkPad T14', 'S' => 'SN006', 'AC' => 'W11',
                'AL' => '#N/A',
            ] + $common,
            // Adquisición no numérica + Estatus sin homologar.
            10 => [
                'A' => 1005, 'B' => 'Sofia Torres',
                'P' => 'Portátil', 'Q' => 'Dell', 'R' => 'Latitude 3420', 'S' => 'SN007', 'AC' => 'W10',
                'AD' => 'En validación', 'AP' => 'Prestamo',
            ] + $common,
            // Mismo número de empleado que la fila 4 (2° activo de Juan Perez) —
            // repite el mismo Jefe que la fila 4 a propósito: el comando usa
            // "última fila gana" para los campos de jerarquía (igual que
            // `updateOrCreate` para el resto de los campos de Empleado), así
            // que si esta fila dejara "Jefe" en blanco borraría la resolución
            // de la fila 4 en vez de simplemente no repetirla.
            11 => [
                'A' => 1001, 'B' => 'Juan Perez', 'G' => 'Maria Lopez',
                'P' => 'Monitor', 'Q' => 'Samsung', 'R' => '24 pulgadas', 'S' => 'SN008', 'AC' => 'NA',
            ] + $common,
            // Sin número de empleado (equipo en stock, sin dueño).
            12 => [
                'A' => '', 'B' => 'Equipo en stock',
                'P' => 'Portátil', 'Q' => 'Dell', 'R' => 'Latitude 5420', 'S' => 'SN009', 'AC' => 'W10',
                'AP' => 'Pendiente por analisis',
            ],
            // Sin Tipo de Equipo (FK requerida, no se puede crear el Asset).
            13 => [
                'A' => 1006, 'B' => 'Diego Ramirez',
                'P' => '', 'S' => 'SN-SIN-TIPO',
            ] + $common,
            // Modelo sin Marca (se omite el Modelo, el Asset se crea igual).
            14 => [
                'A' => 1007, 'B' => 'Elena Castro',
                'P' => 'Portátil', 'Q' => '', 'R' => 'Latitude X1', 'S' => 'SN010', 'AC' => 'W10',
            ] + $common,
        ];

        foreach ($overrides as $rowNumber => $columns) {
            $rows[$rowNumber] = $columns + $rows[$rowNumber];
        }

        $rows += $extraRows;

        if ($directivos !== []) {
            // Hoja curada: A Nombre, B Nivel, C Número, D Variantes (|), E Puesto, F Área, G Empresa, H Correo.
            $hoja = $spreadsheet->createSheet();
            $hoja->setTitle('Directores y Gerentes');

            foreach (['Nombre', 'Nivel', 'Número de empleado', 'Variantes', 'Puesto', 'Área', 'Empresa', 'Correo'] as $i => $label) {
                $hoja->setCellValue(chr(65 + $i).'1', $label);
            }

            foreach (array_values($directivos) as $i => $directivo) {
                foreach (array_values($directivo) as $j => $value) {
                    if ($value !== '' && $value !== null) {
                        $hoja->setCellValue(chr(65 + $j).(2 + $i), $value);
                    }
                }
            }
        }

        if ($otrosRows !== []) {
            // "Otros Activos": mismo layout que Activos; solo se importan los monitores.
            $otros = $spreadsheet->createSheet();
            $otros->setTitle('Otros Activos');

            foreach ($headers as $col => $label) {
                $otros->setCellValue($col.'3', $label);
            }

            foreach (array_values($otrosRows) as $i => $otroRow) {
                foreach ($otroRow + $common as $col => $value) {
                    $otros->setCellValue($col.(4 + $i), $value);
                }
            }
        }

        if ($pendientesSeries !== []) {
            // Hoja que el comando no importa; solo lee sus series.
            $pendientes = $spreadsheet->createSheet();
            $pendientes->setTitle('Pendientes');
            $pendientes->setCellValue('S3', 'Serie');

            foreach (array_values($pendientesSeries) as $i => $serie) {
                $pendientes->setCellValue('S'.(4 + $i), $serie);
            }
        }

        if ($stockRows !== []) {
            $stock = $spreadsheet->createSheet();
            $stock->setTitle('Stock JAD');

            foreach (['Tipo', 'Marca', 'Modelo', 'Serie', 'WIFI', 'Ethernet', 'Procesador', 'Generacion', 'Disco Duro', 'RAM', 'S.O.', 'Adquisición', 'Año', 'Nota Adquisicion', 'Observaciones'] as $i => $label) {
                $stock->setCellValue(chr(65 + $i).'2', $label);
            }

            foreach (array_values($stockRows) as $i => $stockRow) {
                foreach (['A' => 'tipo', 'B' => 'marca', 'C' => 'modelo', 'D' => 'serie', 'N' => 'nota'] as $col => $key) {
                    $stock->setCellValue($col.(3 + $i), $stockRow[$key] ?? '');
                }
            }
        }

        foreach ($rows as $rowNumber => $columns) {
            foreach ($columns as $col => $value) {
                if ($value === '') {
                    continue;
                }
                $sheet->setCellValue($col.$rowNumber, $value);
            }
        }

        $path = sys_get_temp_dir().DIRECTORY_SEPARATOR.'gestionti_fixture_'.uniqid().'.xlsx';

        (new XlsxWriter($spreadsheet))->save($path);

        return $path;
    }
}
