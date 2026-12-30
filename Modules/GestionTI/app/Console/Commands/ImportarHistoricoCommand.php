<?php

namespace Modules\GestionTI\Console\Commands;

use App\Support\HoraLocal;
use Illuminate\Console\Command;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Modules\GestionTI\Console\Commands\Support\RowRangeReadFilter;
use Modules\GestionTI\Models\Area;
use Modules\GestionTI\Models\Asset;
use Modules\GestionTI\Models\AssetAssignment;
use Modules\GestionTI\Models\AssetCompliance;
use Modules\GestionTI\Models\EbsRequisition;
use Modules\GestionTI\Models\Empleado;
use Modules\GestionTI\Models\Empresa;
use Modules\GestionTI\Models\EstatusActivo;
use Modules\GestionTI\Models\Almacenamiento;
use Modules\GestionTI\Models\Licencia;
use Modules\GestionTI\Models\Marca;
use Modules\GestionTI\Models\Modelo;
use Modules\GestionTI\Models\Procesador;
use Modules\GestionTI\Models\Propiedad;
use Modules\GestionTI\Models\Proveedor;
use Modules\GestionTI\Models\Puesto;
use Modules\GestionTI\Models\Ram;
use Modules\GestionTI\Models\SistemaOperativo;
use Modules\GestionTI\Models\TipoDisco;
use Modules\GestionTI\Models\TipoEquipo;
use Modules\GestionTI\Models\Ubicacion;
use Modules\GestionTI\Models\UnidadNegocio;
use Modules\GestionTI\Models\Validador;
use Modules\GestionTI\Support\ClaveCatalogo;
use Modules\GestionTI\Support\EspecificacionVacia;
use Modules\GestionTI\Support\FormatoEspecificacion;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Shared\Date as ExcelDate;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx as XlsxWriter;
use Throwable;

/**
 * Migración "big bang" del Excel histórico de inventario TI hacia las tablas
 * de la Fase 1 (catálogos) y la capa mínima de la Fase 2 (Asset /
 * AssetCompliance / AssetAssignment).
 *
 * Ver docs/gestionti-progreso.md — sección "Excel histórico" para el layout
 * exacto de columnas, y la entrada de Fase 2 para todas las decisiones de
 * homologación / mapeo / limitaciones documentadas de este comando.
 */
class ImportarHistoricoCommand extends Command
{
    protected $signature = 'gestionti:importar-historico
        {--path= : Ruta al .xlsx de inventario (default: storage/app/imports/Inventario.xlsx)}
        {--dry-run : Corre todo dentro de una transacción que se revierte al final, sin persistir nada}
        {--report= : Ruta de salida del reporte de reconciliación .xlsx}';

    protected $description = 'Importa/actualiza el Excel de inventario TI hacia los catálogos y Asset/AssetCompliance/AssetAssignment (re-ejecutable: reconcilia por número de serie).';

    private const SHEET_NAME = 'Activos';

    private const HEADER_ROW = 3;

    private const FIRST_DATA_ROW = 4;

    /** Margen amplio sobre las ~3799 filas reales conocidas (ver RowRangeReadFilter). */
    private const ROW_SCAN_CAP = 20000;

    private const COL_NUMERO_EMPLEADO = 'A';

    private const COL_NOMBRE = 'B';

    private const COL_CORREO = 'C';

    private const COL_PUESTO = 'D';

    private const COL_AREA = 'F';

    private const COL_JEFE_INMEDIATO = 'G';

    private const COL_UBICACION = 'H';

    private const COL_UNIDAD_NEGOCIO = 'J';

    private const COL_EMPRESA_RAZON_SOCIAL = 'K';

    private const COL_EMPRESA_NOMBRE_COMERCIAL = 'L';

    private const COL_DIRECTOR = 'N';

    private const COL_DIRECTOR_EJECUTIVO = 'O';

    private const COL_TIPO = 'P';

    private const COL_MARCA = 'Q';

    private const COL_MODELO = 'R';

    private const COL_SERIE = 'S';

    private const COL_EQUIPO_DOMINIO = 'T';

    private const COL_USUARIO_DOMINIO = 'U';

    private const COL_HOSTNAME = 'V';

    private const COL_WIFI = 'W';

    private const COL_ETHERNET = 'X';

    private const COL_PROCESADOR = 'Y';

    private const COL_GENERACION = 'Z';

    private const COL_DISCO_DURO = 'AA';

    private const COL_RAM = 'AB';

    private const COL_SO = 'AC';

    private const COL_ADQUISICION = 'AD';

    private const COL_NOTA_ADQUISICION = 'AF';

    private const COL_FECHA_VALIDACION = 'AG';

    private const COL_VALIDADO_POR = 'AH';

    private const COL_PROVEEDOR = 'AJ';

    private const COL_PROPIEDAD = 'AK';

    private const COL_COSTO = 'AL';

    private const COL_CROWDSTRIKE = 'AM';

    private const COL_LICENCIA_1 = 'AN';

    private const COL_LICENCIA_2 = 'AO';

    private const COL_ESTATUS = 'AP';

    private const COL_OBSERVACIONES = 'AR';

    private const COL_BITLOCKER = 'AS';

    private const COL_MTTO_PREVENTIVO = 'AT';

    /** Columnas revisadas para detectar la última fila real con datos (columna A no siempre basta, ver progreso.md). */
    private const SCAN_COLUMNS = [
        'A', 'B', 'C', 'D', 'F', 'G', 'H', 'J', 'K', 'L', 'N', 'O', 'P', 'Q', 'R', 'S',
        'T', 'U', 'V', 'W', 'X', 'Y', 'Z', 'AA', 'AB', 'AC', 'AD', 'AF', 'AG', 'AH',
        'AJ', 'AK', 'AL', 'AM', 'AN', 'AO', 'AP', 'AR', 'AS', 'AT',
    ];

    /**
     * Homologación de Tipo de Equipo (punto 1 del prompt). Match EXACTO
     * (case-sensitive, sin normalizar acentos/mayúsculas) contra los 3
     * valores históricos conocidos — cualquier otra grafía (incluidas
     * variantes de capitalización como "MONITOR" o "Portatil" sin acento) cae
     * en la rama "fuera de alcance" y se migra tal cual, de solo consulta.
     */
    private const TIPO_HOMOLOGACION = [
        // Nombres canónicos tal cual (las hojas "Stock" del Excel nuevo traen "Laptop").
        'Laptop' => ['nombre' => 'Laptop', 'en_alcance' => true],
        'PC de Escritorio' => ['nombre' => 'PC de Escritorio', 'en_alcance' => true],
        'Desktop' => ['nombre' => 'PC de Escritorio', 'en_alcance' => true],
        'Portátil' => ['nombre' => 'Laptop', 'en_alcance' => true],
        'Sobremesa' => ['nombre' => 'PC de Escritorio', 'en_alcance' => true],
        'Monitor' => ['nombre' => 'Monitor', 'en_alcance' => true],
    ];

    /**
     * Homologación best-effort de Estatus (columna AP) contra los 5 códigos
     * base sembrados por GestionTIDatabaseSeeder. Comparación case-insensitive
     * y con y sin acentos. Cualquier valor no listado aquí (incluyendo vacío)
     * cae a `sin_estatus` (estatus del catálogo, no es `en_stock`) y se marca
     * en el reporte de reconciliación. `prestamo` y `sin_estatus` no vienen en
     * el sembrado base: se crean la primera vez que hacen falta, dentro de la
     * transacción (un dry-run no deja nada).
     */
    private const ESTATUS_EXTRA = [
        'prestamo' => 'Préstamo',
        'sin_estatus' => 'Sin estatus',
    ];

    private const ESTATUS_HOMOLOGACION = [
        'prestamo' => 'prestamo',
        'préstamo' => 'prestamo',
        'asignado' => 'asignado',
        'disponible para reasignación' => 'en_stock',
        'disponible para reasignacion' => 'en_stock',
        'para reasignar' => 'en_stock',
        'reasignado de recuperación' => 'asignado',
        'reasignado de recuperacion' => 'asignado',
    ];

    /**
     * Hojas "Stock" del Excel actualizado: equipos nuevos en bodega. Casi todos
     * ya vienen también en "Activos"; solo se dan de alta (en_stock, sin
     * asignación) los que no están en Activos ni en la base. Layout por hoja.
     */
    private const STOCK_SHEETS = [
        'Stock JAD' => [
            'first' => 3,
            'cols' => ['tipo' => 'A', 'marca' => 'B', 'modelo' => 'C', 'serie' => 'D', 'wifi' => 'E', 'eth' => 'F', 'proc' => 'G', 'gen' => 'H', 'disco' => 'I', 'ram' => 'J', 'so' => 'K', 'adq' => 'L', 'nota' => 'N', 'obs' => 'O'],
        ],
        'Stock NVO Proveedor Iqteck' => [
            'first' => 3,
            'cols' => ['tipo' => 'A', 'marca' => 'B', 'modelo' => 'C', 'serie' => 'D', 'wifi' => 'E', 'eth' => 'F', 'proc' => 'G', 'gen' => 'H', 'disco' => 'I', 'ram' => 'J', 'so' => 'K', 'adq' => 'L', 'nota' => 'N', 'obs' => 'O'],
        ],
        'Stock Stellantis' => [
            'first' => 4,
            'cols' => ['tipo' => 'P', 'marca' => 'Q', 'modelo' => 'R', 'serie' => 'S', 'host' => 'V', 'wifi' => 'W', 'eth' => 'X', 'proc' => 'Y', 'gen' => 'Z', 'disco' => 'AA', 'ram' => 'AB', 'so' => 'AC', 'adq' => 'AD', 'nota' => 'AF', 'obs' => 'AR'],
        ],
    ];

    private const STOCK_ROW_CAP = 2000;

    /**
     * Hojas del libro que NO se importan (los equipos que no son laptop/PC y
     * los que aún no tienen empleado real) pero cuyas series se leen para no
     * dar de alta como stock un equipo que ya está en una de ellas.
     * Mismo layout de columnas que "Activos".
     */
    private const OTHER_SHEETS = ['Otros Activos', 'Pendientes'];

    private const OTROS_ACTIVOS_SHEET = 'Otros Activos';

    /**
     * Hoja curada a mano con los directores / jefes-gerentes: una fila por
     * persona (encabezados en la fila 1, datos desde la fila 2). Columnas:
     * A Nombre, B Nivel (Director Ejecutivo / Director / Jefe / Gerente),
     * C Número de empleado (vacío = provisional 999001+), D Variantes del
     * nombre separadas por "|", E Puesto, F Área, G Empresa, H Correo.
     */
    private const DIRECTIVOS_SHEET = 'Directores y Gerentes';

    /**
     * Grafías de Tipo de Equipo (sin acentos y en minúsculas) que se
     * homologan a uno de los 3 tipos canónicos de TIPO_HOMOLOGACION. El resto
     * de los valores se sigue creando tal cual, fuera de alcance.
     */
    private const TIPO_VARIANTES = [
        'portatil' => 'Portátil',
        'prtatil' => 'Portátil',
        'laptop' => 'Portátil',
        'sobremesa' => 'Sobremesa',
        'desktop' => 'Sobremesa',
        'monitor' => 'Monitor',
        'montitor' => 'Monitor',
        'pantalla' => 'Monitor',
    ];

    /** Valores de la columna A ("Empleado") que describen el estado del equipo, no a una persona. */
    private const PLACEHOLDERS_ESTADO = [
        'pendiente', 'no aplica', 'na', 'n/a', 'disponible', 'diponible', 'resguardo', 'resguardado',
        'no localizado', 'no procede', 'diagnostico', 'diagnóstico',
    ];

    private const DRY_RUN_SENTINEL = '__gestionti_importar_historico_dry_run__';

    private bool $dryRun = false;

    private array $summary = [];

    private array $report = [];

    /** @var array<string, array{empleado_id:int, nombre:string, jefe:string, director:string, director_ejecutivo:string}> */
    private array $jerarquiaRaw = [];

    private array $puestoCache = [];

    private array $areaCache = [];

    private array $ubicacionCache = [];

    private array $unidadNegocioCache = [];

    private array $empresaCache = [];

    private array $marcaCache = [];

    private array $modeloCache = [];

    private array $sistemaOperativoCache = [];

    private array $procesadorCache = [];

    private array $ramCache = [];

    private array $almacenamientoCache = [];

    private array $tipoDiscoCache = [];

    private array $licenciaCache = [];

    private array $propiedadCache = [];

    private array $proveedorCache = [];

    private array $validadorCache = [];

    /** @var array<string, array{id:int, nombre:string}> */
    private array $tipoEquipoCache = [];

    /** @var array<string, array{0:int, 1:string}> tipos canónicos ya resueltos en esta corrida */
    private array $tipoCanonicalCache = [];

    private array $estatusIdByCodigo = [];

    /** @var array<string, array{id:int, origen:string}> serie normalizada => activo existente en BD */
    private array $serieIndex = [];

    /** @var array<int, bool> asset_id => tiene alguna asignación registrada desde el portal */
    private array $portalManaged = [];

    /** @var list<array{id:int, tipo:?int, marca:?int, modelo:?int, host:?string, empleado:string}> activos históricos sin serie */
    private array $sinSerieCandidates = [];

    /** @var array<int, bool> activos ya tocados en esta corrida (evita empatar dos filas con el mismo activo) */
    private array $touchedAssetIds = [];

    /** @var array<string, bool> series ya vistas en esta corrida */
    private array $seriesVistas = [];

    /** @var array<string, bool> series presentes en la hoja Activos de este archivo */
    private array $seriesActivos = [];

    /** @var array<string, bool> series de las hojas "Otros Activos" y "Pendientes" (no se importan) */
    private array $seriesOtrasHojas = [];

    /** @var array<string, bool> folios de requisiciones de EBS ya importadas */
    private array $ebsCodes = [];

    /** @var list<array{fila:int, nombre:string, nivel:?string, nivel_raw:string, numero:string, variantes:list<string>, puesto:string, area:string, empresa:string, correo:string}> */
    private array $directivosRows = [];

    /** @var array<string, int> nombre normalizado (canónico o variante) => empleado id, de la hoja de directivos */
    private array $aliasEmpleado = [];

    /** @var array<int, true> empleados con nivel fijado por la hoja (no se deriva) */
    private array $nivelExplicito = [];

    /** @var array<int, array<string, true>> empleado id => roles con los que lo referencia la jerarquía */
    private array $referenciados = [];

    /** @var array<string, list<int>> nombre normalizado => empleados con número provisional ya existentes */
    private array $provisionalesPorNombre = [];

    private ?Spreadsheet $workbook = null;

    /** Prefijo de hoja para las referencias de fila de los reportes ('' = hoja Activos). */
    private string $rowPrefix = '';

    public function handle(): int
    {
        $this->dryRun = (bool) $this->option('dry-run');
        $path = $this->option('path') ?: storage_path('app/imports/Inventario.xlsx');
        $reportPath = $this->option('report') ?: storage_path('app/imports/reporte-reconciliacion-'.HoraLocal::ahora()->format('Ymd-His').'.xlsx');

        if (! is_file($path)) {
            $this->error("No se encontró el archivo Excel en: {$path}");

            return self::FAILURE;
        }

        $this->initState();

        // No se restaura el memory_limit al final a propósito: el proceso CLI
        // termina junto con el comando, y forzar el límite hacia abajo después
        // de procesar miles de filas puede fallar si el uso actual ya lo
        // superó (ErrorException de PHP al intentar "encoger" el límite).
        set_time_limit(0);
        ini_set('memory_limit', '1024M');

        try {
            $sheet = $this->loadWorkbook($path);
        } catch (Throwable $e) {
            $this->error('No se pudo leer el archivo Excel: '.$e->getMessage());

            return self::FAILURE;
        }

        $lastRow = $this->detectLastDataRow($sheet);

        if ($lastRow < self::FIRST_DATA_ROW) {
            $this->warn('No se encontraron filas de datos en la hoja "Activos".');

            return self::SUCCESS;
        }

        $this->info(sprintf(
            'Procesando filas %d a %d de la hoja "%s" (%s)...',
            self::FIRST_DATA_ROW,
            $lastRow,
            self::SHEET_NAME,
            $this->dryRun ? 'dry-run, sin persistir' : 'ejecución real'
        ));

        try {
            $this->preloadCatalogCaches();
        } catch (Throwable $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $rolledBackForDryRun = false;

        try {
            DB::transaction(function () use ($sheet, $lastRow): void {
                $this->importRows($sheet, $lastRow);
                $this->importMonitoresDeOtrosActivos();
                $this->importStockSheets();
                $this->importDirectivos();
                $this->resolveJerarquia();
                $this->derivarNiveles();

                if ($this->dryRun) {
                    throw new \RuntimeException(self::DRY_RUN_SENTINEL);
                }
            });
        } catch (\RuntimeException $e) {
            if ($e->getMessage() !== self::DRY_RUN_SENTINEL) {
                throw $e;
            }
            $rolledBackForDryRun = true;
        }

        $reportWritten = false;

        try {
            $this->writeReport($reportPath);
            $reportWritten = true;
        } catch (Throwable $e) {
            $this->warn('No se pudo escribir el reporte de reconciliación: '.$e->getMessage());
        }

        $this->printSummary($reportWritten ? $reportPath : null, $rolledBackForDryRun);

        return self::SUCCESS;
    }

    private function initState(): void
    {
        $this->summary = [
            'filas_procesadas' => 0,
            'filas_con_error' => 0,
            'filas_sin_numero_empleado' => 0,
            'filas_sin_tipo_equipo' => 0,
            'empleados_creados' => 0,
            'empleados_actualizados' => 0,
            'assets_creados' => 0,
            'assets_actualizados' => 0,
            'assets_validados_respetados' => 0,
            'assets_omitidos_portal' => 0,
            'series_repetidas_archivo' => 0,
            'filas_sin_serie' => 0,
            'asset_compliances_creados' => 0,
            'asset_assignments_creados' => 0,
            'asignaciones_reasignadas' => 0,
            'filas_empleado_no_numerico' => 0,
            'sic_folios_ligados' => 0,
            'sic_folios_no_encontrados' => 0,
            'monitores_de_otros_activos' => 0,
            'stock_creados' => 0,
            'stock_omitido_otras_hojas' => 0,
            'directivos_creados' => 0,
            'directivos_actualizados' => 0,
            'directivos_no_creados' => 0,
            'provisionales_promovidos' => 0,
            'niveles_derivados' => 0,
            'costos_no_numericos' => 0,
            'estatus_no_mapeados' => 0,
            'modelos_omitidos_por_marca' => 0,
            'jerarquia_no_resuelta' => 0,
            'catalogos_creados' => [
                'puestos' => 0,
                'areas' => 0,
                'ubicaciones' => 0,
                'unidades_negocio' => 0,
                'empresas' => 0,
                'marcas' => 0,
                'modelos' => 0,
                'sistemas_operativos' => 0,
                'procesadores' => 0,
                'rams' => 0,
                'almacenamientos' => 0,
                'tipos_disco' => 0,
                'licencias' => 0,
                'propiedades' => 0,
                'proveedores' => 0,
                'validadores' => 0,
                'tipos_equipo' => 0,
            ],
        ];

        $this->report = [
            'jerarquia_no_resuelta' => [],
            'modelos_omitidos' => [],
            'estatus_no_mapeados' => [],
            'sin_numero_empleado' => [],
            'sin_tipo_equipo' => [],
            'errores_fila' => [],
            'omitidos_portal' => [],
            'series_repetidas' => [],
            'reasignaciones' => [],
            'empleado_no_numerico' => [],
            'sic_no_encontrados' => [],
            'stock_creado' => [],
            'stock_omitido' => [],
            'directivos_creados' => [],
            'directivos_no_creados' => [],
            'promociones' => [],
        ];

        $this->jerarquiaRaw = [];
        // Secuencia de `codigo` de Asset — vive en Asset::generateCodigo()
        // (compartida con la pantalla de Recepción de Proveedor, Fase 3) en
        // vez de un caché propio de este comando; se resetea aquí para que
        // esta corrida siempre arranque de un `max(codigo)` fresco.
        Asset::resetCodigoSequenceCache();
        $this->puestoCache = [];
        $this->areaCache = [];
        $this->ubicacionCache = [];
        $this->unidadNegocioCache = [];
        $this->empresaCache = [];
        $this->marcaCache = [];
        $this->modeloCache = [];
        $this->sistemaOperativoCache = [];
        $this->procesadorCache = [];
        $this->ramCache = [];
        $this->almacenamientoCache = [];
        $this->tipoDiscoCache = [];
        $this->licenciaCache = [];
        $this->propiedadCache = [];
        $this->proveedorCache = [];
        $this->validadorCache = [];
        $this->tipoEquipoCache = [];
        $this->tipoCanonicalCache = [];
        $this->estatusIdByCodigo = [];
        $this->serieIndex = [];
        $this->portalManaged = [];
        $this->sinSerieCandidates = [];
        $this->touchedAssetIds = [];
        $this->seriesVistas = [];
        $this->seriesActivos = [];
        $this->seriesOtrasHojas = [];
        $this->ebsCodes = [];
        $this->workbook = null;
        $this->rowPrefix = '';
        $this->directivosRows = [];
        $this->aliasEmpleado = [];
        $this->nivelExplicito = [];
        $this->referenciados = [];
        $this->provisionalesPorNombre = [];
    }

    /**
     * Carga la hoja "Activos" y, si existen, las hojas "Stock" (el archivo
     * viejo no las traía). El resto de las hojas (Bajas, Donaciones, Compras)
     * no se leen: están fuera del alcance de esta importación.
     */
    private function loadWorkbook(string $path): Worksheet
    {
        $reader = IOFactory::createReaderForFile($path);
        $reader->setReadDataOnly(true);
        $reader->setReadFilter(new RowRangeReadFilter(self::ROW_SCAN_CAP));

        $available = $reader->listWorksheetNames($path);
        $wanted = array_values(array_intersect($available, array_merge([self::SHEET_NAME, self::DIRECTIVOS_SHEET], array_keys(self::STOCK_SHEETS), self::OTHER_SHEETS)));

        if (! in_array(self::SHEET_NAME, $wanted, true)) {
            throw new \RuntimeException('El archivo no tiene una hoja llamada "'.self::SHEET_NAME.'".');
        }

        $reader->setLoadSheetsOnly($wanted);
        $this->workbook = $reader->load($path);
        $this->collectSeriesOfOtherSheets();
        $this->parseDirectivosSheet();

        return $this->workbook->getSheetByName(self::SHEET_NAME);
    }

    private function parseDirectivosSheet(): void
    {
        $sheet = $this->workbook?->getSheetByName(self::DIRECTIVOS_SHEET);

        if (! $sheet) {
            return;
        }

        $last = min($sheet->getHighestRow(), self::ROW_SCAN_CAP);

        for ($row = 2; $row <= $last; $row++) {
            $get = fn (string $col): string => $this->clean($sheet->getCell($col.$row)->getValue());
            $nombre = $get('A');

            if ($nombre === '') {
                continue;
            }

            $nivelRaw = $get('B');
            $nivelKey = preg_replace('/[^a-z]/', '', Empleado::normalizarNombre($nivelRaw));
            $nivel = match ($nivelKey) {
                'directorejecutivo' => Empleado::NIVEL_DIRECTOR_EJECUTIVO,
                'director' => Empleado::NIVEL_DIRECTOR,
                'jefegerente', 'gerentejefe', 'jefe', 'gerente', 'jefeogerente', 'jefeinmediato' => Empleado::NIVEL_JEFE_GERENTE,
                default => null,
            };

            $variantes = array_values(array_filter(array_map(
                fn ($v) => $this->clean($v),
                preg_split('/[|;\n]+/u', $get('D')) ?: []
            ), fn ($v) => $v !== ''));

            $this->directivosRows[] = [
                'fila' => $row,
                'nombre' => $nombre,
                'nivel' => $nivel,
                'nivel_raw' => $nivelRaw,
                'numero' => $get('C'),
                'variantes' => $variantes,
                'puesto' => $get('E'),
                'area' => $get('F'),
                'empresa' => $get('G'),
                'correo' => $get('H'),
            ];
        }
    }

    private function collectSeriesOfOtherSheets(): void
    {
        foreach (self::OTHER_SHEETS as $name) {
            $sheet = $this->workbook->getSheetByName($name);

            if (! $sheet) {
                continue;
            }

            $last = min($sheet->getHighestRow(), self::ROW_SCAN_CAP);

            for ($row = self::FIRST_DATA_ROW; $row <= $last; $row++) {
                $key = $this->normSerie($this->clean($sheet->getCell(self::COL_SERIE.$row)->getValue()));

                if ($key !== '') {
                    $this->seriesOtrasHojas[$key] = true;
                }
            }
        }
    }

    private function detectLastDataRow(Worksheet $sheet): int
    {
        $lastRow = self::HEADER_ROW;
        $maxScan = min(self::ROW_SCAN_CAP, max($sheet->getHighestRow(), self::FIRST_DATA_ROW));

        for ($row = self::FIRST_DATA_ROW; $row <= $maxScan; $row++) {
            foreach (self::SCAN_COLUMNS as $col) {
                $value = $sheet->getCell($col.$row)->getValue();
                if ($value !== null && $this->clean($value) !== '') {
                    $lastRow = $row;
                    break;
                }
            }
        }

        return $lastRow;
    }

    private function preloadCatalogCaches(): void
    {
        $this->puestoCache = Puesto::query()->pluck('id', 'nombre')->all();
        $this->areaCache = Area::query()->pluck('id', 'nombre')->all();
        $this->ubicacionCache = Ubicacion::query()->pluck('id', 'nombre')->all();
        $this->unidadNegocioCache = UnidadNegocio::query()->pluck('id', 'nombre')->all();
        $this->marcaCache = Marca::query()->pluck('id', 'nombre')->all();
        $this->sistemaOperativoCache = $this->cacheEspecificacion(SistemaOperativo::class, FormatoEspecificacion::SISTEMA_OPERATIVO);
        $this->procesadorCache = $this->cacheEspecificacion(Procesador::class, FormatoEspecificacion::PROCESADOR);
        $this->ramCache = $this->cacheEspecificacion(Ram::class, FormatoEspecificacion::RAM);
        $this->almacenamientoCache = $this->cacheEspecificacion(Almacenamiento::class, FormatoEspecificacion::ALMACENAMIENTO);
        $this->tipoDiscoCache = TipoDisco::query()->pluck('id', 'nombre')->all();
        $this->licenciaCache = Licencia::query()->pluck('id', 'nombre')->all();
        $this->propiedadCache = Propiedad::query()->pluck('id', 'nombre')->all();
        $this->validadorCache = Validador::query()->pluck('id', 'nombre')->all();

        foreach (Empresa::query()->get(['id', 'razon_social']) as $empresa) {
            $this->empresaCache[$empresa->razon_social] = $empresa->id;
        }

        foreach (Proveedor::query()->get(['id', 'razon_social']) as $proveedor) {
            $this->proveedorCache[$proveedor->razon_social] = $proveedor->id;
        }

        foreach (Modelo::query()->get(['id', 'nombre', 'marca_id']) as $modelo) {
            $this->modeloCache[$modelo->marca_id.'|'.$modelo->nombre] = $modelo->id;
        }

        foreach (TipoEquipo::query()->get(['id', 'nombre']) as $tipo) {
            $this->tipoEquipoCache[$tipo->nombre] = ['id' => $tipo->id, 'nombre' => $tipo->nombre];
        }

        $this->estatusIdByCodigo = EstatusActivo::query()->pluck('id', 'codigo')->all();

        foreach (['en_stock', 'reservado', 'asignado', 'en_reparacion', 'baja'] as $codigoBase) {
            if (! array_key_exists($codigoBase, $this->estatusIdByCodigo)) {
                throw new \RuntimeException(
                    "Falta el estatus base '{$codigoBase}' en la tabla estatus_activo — corre primero `php artisan module:seed GestionTI`."
                );
            }
        }

        $this->preloadAssetIndexes();
    }

    /**
     * Índices para reconciliar en vez de duplicar: activos existentes por
     * número de serie normalizado, activos con asignaciones hechas desde el
     * portal (no se pisan), activos históricos sin serie (clave de respaldo) y
     * folios de las requisiciones de EBS ya importadas.
     */
    private function preloadAssetIndexes(): void
    {
        foreach (Asset::query()->whereNotNull('numero_serie')->get(['id', 'numero_serie', 'origen_tipo']) as $asset) {
            $key = $this->normSerie($asset->numero_serie);

            if ($key !== '' && ! isset($this->serieIndex[$key])) {
                $this->serieIndex[$key] = ['id' => $asset->id, 'origen' => (string) $asset->origen_tipo];
            }
        }

        $this->portalManaged = AssetAssignment::query()
            ->whereNotNull('registrado_por_user_id')
            ->distinct()
            ->pluck('asset_id')
            ->mapWithKeys(fn ($id) => [(int) $id => true])
            ->all();

        $openByAsset = DB::table('asset_assignments')
            ->join('empleados', 'empleados.id', '=', 'asset_assignments.empleado_id')
            ->whereNull('asset_assignments.fecha_devolucion')
            ->pluck('empleados.numero_empleado', 'asset_assignments.asset_id')
            ->all();

        foreach (Asset::query()->whereNull('numero_serie')->where('origen_tipo', 'migracion_historica')->orderBy('id')->get(['id', 'tipo_equipo_id', 'marca_id', 'modelo_id', 'especificaciones']) as $asset) {
            $this->sinSerieCandidates[] = [
                'id' => $asset->id,
                'tipo' => $asset->tipo_equipo_id,
                'marca' => $asset->marca_id,
                'modelo' => $asset->modelo_id,
                'host' => $asset->especificaciones['hostname'] ?? null,
                'empleado' => (string) ($openByAsset[$asset->id] ?? ''),
            ];
        }

        foreach (Empleado::query()->whereRaw('LENGTH(numero_empleado) >= 6')->get(['id', 'numero_empleado', 'nombre']) as $empleado) {
            if (Empleado::esNumeroProvisional($empleado->numero_empleado)) {
                $this->provisionalesPorNombre[Empleado::normalizarNombre($empleado->nombre)][] = $empleado->id;
            }
        }

        // Las variantes de la hoja de directivos apuntan al mismo provisional que su nombre canónico.
        foreach ($this->directivosRows as $fila) {
            $ids = $this->provisionalesPorNombre[Empleado::normalizarNombre($fila['nombre'])] ?? [];

            if (count($ids) === 1) {
                foreach ($fila['variantes'] as $variante) {
                    $this->provisionalesPorNombre[Empleado::normalizarNombre($variante)] = $ids;
                }
            }
        }

        foreach (EbsRequisition::query()->whereNotNull('code')->pluck('code') as $code) {
            $code = trim((string) $code);

            if ($code !== '') {
                $this->ebsCodes[$code] = true;
            }
        }
    }

    private function normSerie(?string $serie): string
    {
        return strtoupper((string) preg_replace('/[\s\x{00A0}]+/u', '', (string) $serie));
    }

    /** trim() que también quita el espacio no separable (NBSP) que arrastra el Excel. */
    private function clean(mixed $value): string
    {
        return (string) preg_replace('/^[\s\x{00A0}]+|[\s\x{00A0}]+$/u', '', (string) ($value ?? ''));
    }

    /** Referencia de fila para los reportes: número en "Activos", "<hoja> fila N" en otra hoja. */
    private function ref(int $row): int|string
    {
        return $this->rowPrefix === '' ? $row : $this->rowPrefix.' fila '.$row;
    }

    /**
     * Los monitores que el usuario dejó en "Otros Activos" son parte del
     * inventario activo (Laptop/PC/Monitor): se importan igual que los de
     * "Activos". El resto de los tipos de esa hoja no se importa.
     */
    private function importMonitoresDeOtrosActivos(): void
    {
        $sheet = $this->workbook?->getSheetByName(self::OTROS_ACTIVOS_SHEET);

        if (! $sheet) {
            return;
        }

        $this->rowPrefix = self::OTROS_ACTIVOS_SHEET;
        $last = $this->detectLastDataRow($sheet);

        for ($row = self::FIRST_DATA_ROW; $row <= $last; $row++) {
            $tipo = $this->clean($sheet->getCell(self::COL_TIPO.$row)->getValue());

            if ($tipo === '' || $this->canonicalTipoKey($tipo) !== 'Monitor') {
                continue;
            }

            try {
                $this->processRow($sheet, $row);
                $this->summary['monitores_de_otros_activos']++;
            } catch (Throwable $e) {
                $this->summary['filas_con_error']++;
                $this->report['errores_fila'][] = [
                    'fila_excel' => $this->ref($row),
                    'numero_empleado' => $this->clean($sheet->getCell(self::COL_NUMERO_EMPLEADO.$row)->getValue()),
                    'error' => $e->getMessage(),
                ];
            }
        }

        $this->rowPrefix = '';
    }

    private function importRows(Worksheet $sheet, int $lastRow): void
    {
        $total = $lastRow - self::FIRST_DATA_ROW + 1;
        $bar = $this->output->createProgressBar($total);
        $bar->start();

        for ($row = self::FIRST_DATA_ROW; $row <= $lastRow; $row++) {
            try {
                $this->processRow($sheet, $row);
            } catch (Throwable $e) {
                $this->summary['filas_con_error']++;
                $this->report['errores_fila'][] = [
                    'fila_excel' => $this->ref($row),
                    'numero_empleado' => $this->clean($sheet->getCell(self::COL_NUMERO_EMPLEADO.$row)->getValue()),
                    'error' => $e->getMessage(),
                ];
            }

            $bar->advance();
        }

        $bar->finish();
        $this->newLine(2);
    }

    private function processRow(Worksheet $sheet, int $row): void
    {
        $get = function (string $col) use ($sheet, $row): string {
            $value = $sheet->getCell($col.$row)->getValue();

            return $this->clean($value);
        };

        $this->summary['filas_procesadas']++;

        $numeroEmpleado = $get(self::COL_NUMERO_EMPLEADO);
        $nombre = $get(self::COL_NOMBRE);
        $correo = $get(self::COL_CORREO);

        $puestoId = $this->resolveSimpleCatalog(Puesto::class, $get(self::COL_PUESTO), $this->puestoCache, 'puestos');
        $areaId = $this->resolveSimpleCatalog(Area::class, $get(self::COL_AREA), $this->areaCache, 'areas');
        $ubicacionId = $this->resolveSimpleCatalog(Ubicacion::class, $get(self::COL_UBICACION), $this->ubicacionCache, 'ubicaciones');
        $unidadNegocioId = $this->resolveSimpleCatalog(UnidadNegocio::class, $get(self::COL_UNIDAD_NEGOCIO), $this->unidadNegocioCache, 'unidades_negocio');
        $empresaId = $this->resolveEmpresa($get(self::COL_EMPRESA_RAZON_SOCIAL), $get(self::COL_EMPRESA_NOMBRE_COMERCIAL));

        $empleadoId = null;

        if ($numeroEmpleado !== '') {
            if (! preg_match('/^\d+$/', $numeroEmpleado)) {
                $this->registrarEmpleadoNoNumerico($row, $numeroEmpleado, $nombre, $correo, $get(self::COL_SERIE), $get(self::COL_TIPO), $get(self::COL_UBICACION));
            }

            $this->promoverProvisional($numeroEmpleado, $nombre);

            $empleado = Empleado::updateOrCreate(
                ['numero_empleado' => $numeroEmpleado],
                [
                    // `nombre` es NOT NULL en el esquema; si el Excel algún día trae
                    // un número de empleado sin nombre, se usa el propio número como
                    // fallback en vez de tronar (no observado en el archivo real).
                    'nombre' => $nombre !== '' ? $nombre : $numeroEmpleado,
                    'correo' => $correo !== '' ? $correo : null,
                    'puesto_id' => $puestoId,
                    'area_id' => $areaId,
                    'ubicacion_id' => $ubicacionId,
                    'unidad_negocio_id' => $unidadNegocioId,
                    'empresa_id' => $empresaId,
                ]
            );

            if ($empleado->wasRecentlyCreated) {
                $this->summary['empleados_creados']++;
            } else {
                $this->summary['empleados_actualizados']++;
            }

            $empleadoId = $empleado->id;

            // Última fila gana (mismo comportamiento que el resto de los campos
            // de Empleado vía updateOrCreate) — la jerarquía se resuelve en una
            // segunda pasada, una vez que TODOS los empleados existen.
            $this->jerarquiaRaw[$numeroEmpleado] = [
                'empleado_id' => $empleadoId,
                'nombre' => $empleado->nombre,
                'jefe' => $get(self::COL_JEFE_INMEDIATO),
                'director' => $get(self::COL_DIRECTOR),
                'director_ejecutivo' => $get(self::COL_DIRECTOR_EJECUTIVO),
            ];
        } else {
            $this->summary['filas_sin_numero_empleado']++;
            $this->report['sin_numero_empleado'][] = [
                'fila_excel' => $this->ref($row),
                'nombre' => $nombre,
                'numero_serie' => $get(self::COL_SERIE),
            ];
        }

        $serieKey = $this->normSerie($get(self::COL_SERIE));

        if ($serieKey !== '') {
            $this->seriesActivos[$serieKey] = true;
        }

        $tipoRaw = $get(self::COL_TIPO);

        if ($tipoRaw === '') {
            // tipo_equipo_id es una FK requerida en `assets` — sin Tipo no hay
            // forma de dar de alta el Asset de esta fila (1 caso confirmado en
            // el archivo real, fila con solo el número de empleado capturado).
            $this->summary['filas_sin_tipo_equipo']++;
            $this->report['sin_tipo_equipo'][] = [
                'fila_excel' => $this->ref($row),
                'numero_empleado' => $numeroEmpleado,
                'numero_serie' => $get(self::COL_SERIE),
            ];

            return;
        }

        [$tipoEquipoId, $tipoCanonicalNombre] = $this->resolveTipoEquipo($tipoRaw);

        $marcaId = $this->resolveSimpleCatalog(Marca::class, $get(self::COL_MARCA), $this->marcaCache, 'marcas');
        $modeloId = $this->resolveModelo($marcaId, $get(self::COL_MODELO), $row, $numeroEmpleado);
        $sistemaOperativoId = $this->resolveSpecCatalog(SistemaOperativo::class, $this->spec($get(self::COL_SO)), $this->sistemaOperativoCache, 'sistemas_operativos', FormatoEspecificacion::SISTEMA_OPERATIVO);
        $procesadorId = $this->resolveSpecCatalog(Procesador::class, $this->spec($get(self::COL_PROCESADOR)), $this->procesadorCache, 'procesadores', FormatoEspecificacion::PROCESADOR);
        $ramId = $this->resolveSpecCatalog(Ram::class, $this->spec($get(self::COL_RAM)), $this->ramCache, 'rams', FormatoEspecificacion::RAM);
        $almacenamientoId = $this->resolveSpecCatalog(Almacenamiento::class, $this->spec($get(self::COL_DISCO_DURO)), $this->almacenamientoCache, 'almacenamientos', FormatoEspecificacion::ALMACENAMIENTO);
        $tipoDiscoId = $this->resolveTipoDisco($get(self::COL_DISCO_DURO));
        $licencia1Id = $this->resolveSimpleCatalog(Licencia::class, $get(self::COL_LICENCIA_1), $this->licenciaCache, 'licencias');
        $licencia2Id = $this->resolveSimpleCatalog(Licencia::class, $get(self::COL_LICENCIA_2), $this->licenciaCache, 'licencias');
        $propiedadId = $this->resolveSimpleCatalog(Propiedad::class, $get(self::COL_PROPIEDAD), $this->propiedadCache, 'propiedades');
        $proveedorId = $this->resolveProveedor($get(self::COL_PROVEEDOR));
        $validadorId = $this->resolveSimpleCatalog(Validador::class, $get(self::COL_VALIDADO_POR), $this->validadorCache, 'validadores');

        $especificaciones = [
            'equipo_en_dominio' => $this->nullableString($get(self::COL_EQUIPO_DOMINIO)),
            'usuario_dominio' => $this->nullableString($get(self::COL_USUARIO_DOMINIO)),
            'hostname' => $this->nullableString($get(self::COL_HOSTNAME)),
            'mac_wifi' => $this->nullableString($get(self::COL_WIFI)),
            'mac_ethernet' => $this->nullableString($get(self::COL_ETHERNET)),
            'generacion' => $this->nullableString($get(self::COL_GENERACION)),
        ];

        $costoRaw = $get(self::COL_COSTO);
        $costo = null;

        if ($costoRaw !== '') {
            if (is_numeric($costoRaw)) {
                $costo = (float) $costoRaw;
            } else {
                // Ej. "#N/A", "NA", cadenas con formato de moneda ("$20,877.68")
                // o texto libre ("En validación") — se documenta como limitación
                // conocida en docs/gestionti-progreso.md en vez de intentar un
                // parseo heurístico de moneda con formatos ambiguos.
                $this->summary['costos_no_numericos']++;
            }
        }

        $serieRaw = $this->nullableString($get(self::COL_SERIE));
        $notaRaw = $this->nullableString($get(self::COL_NOTA_ADQUISICION));
        $estatusId = $this->resolveEstatus($get(self::COL_ESTATUS), $row, $numeroEmpleado);

        $atributos = [
            'tipo_equipo_id' => $tipoEquipoId,
            'marca_id' => $marcaId,
            'modelo_id' => $modeloId,
            'procesador_id' => $procesadorId,
            'ram_id' => $ramId,
            'almacenamiento_id' => $almacenamientoId,
            'sistema_operativo_id' => $sistemaOperativoId,
            'numero_serie' => $serieRaw,
            'especificaciones' => $especificaciones,
            'costo_adquisicion' => $costo,
            'vendor_id' => $proveedorId,
            'fecha_alta_stock' => $this->parseExcelDate($get(self::COL_ADQUISICION)),
            'ubicacion_actual_id' => $ubicacionId,
            'estatus_id' => $estatusId,
            'propiedad_id' => $propiedadId,
            'nota_adquisicion_original' => $notaRaw,
        ];

        // El tipo de disco solo se escribe cuando el texto lo dice ("256 Gb SSD"): si viene
        // vacío NO se pisa lo que ya se haya asignado al validar el equipo.
        if ($tipoDiscoId !== null) {
            $atributos['tipo_disco_id'] = $tipoDiscoId;
        }

        $compliance = [
            'crowdstrike' => $this->parseTriStateBool($get(self::COL_CROWDSTRIKE)),
            'bitlocker' => $this->parseTriStateBool($get(self::COL_BITLOCKER)),
            'licencia_1_id' => $licencia1Id,
            'licencia_2_id' => $licencia2Id,
            'mantenimiento_preventivo' => $this->parseExcelDate($get(self::COL_MTTO_PREVENTIVO)),
            'fecha_validacion' => $this->parseExcelDate($get(self::COL_FECHA_VALIDACION)),
            'validado_por_id' => $validadorId,
        ];

        // Reconciliación por número de serie normalizado (respaldo para filas sin
        // serie: tipo + marca + modelo + hostname + empleado). Una serie ya vista
        // en esta misma corrida es un error del archivo, no un activo nuevo.
        if ($serieKey !== '' && isset($this->seriesVistas[$serieKey])) {
            $this->summary['series_repetidas_archivo']++;
            $this->report['series_repetidas'][] = [
                'fila_excel' => $this->ref($row),
                'numero_empleado' => $numeroEmpleado,
                'numero_serie' => $serieRaw,
            ];

            return;
        }

        if ($serieKey === '') {
            $this->summary['filas_sin_serie']++;
        } else {
            $this->seriesVistas[$serieKey] = true;
        }

        $existing = $this->findExistingAsset($serieKey, $tipoEquipoId, $marcaId, $modeloId, $especificaciones['hostname'], $numeroEmpleado);

        if ($existing !== null && ($existing['origen'] !== 'migracion_historica' || isset($this->portalManaged[$existing['id']]))) {
            // Lo que entró por Recepción / registro manual o ya se asignó desde el
            // portal es del portal: el Excel no lo toca.
            $this->touchedAssetIds[$existing['id']] = true;
            $this->summary['assets_omitidos_portal']++;
            $this->report['omitidos_portal'][] = [
                'fila_excel' => $this->ref($row),
                'numero_serie' => $serieRaw,
                'numero_empleado' => $numeroEmpleado,
                'motivo' => $existing['origen'] !== 'migracion_historica'
                    ? 'Origen: '.$existing['origen']
                    : 'Con asignaciones registradas desde el portal',
            ];

            return;
        }

        $sicFolio = $empleadoId !== null ? $this->resolveSicFolio($notaRaw, $row, $numeroEmpleado) : null;

        if ($existing !== null) {
            $asset = Asset::findOrFail($existing['id']);

            // Lo capturado en el portal al validar físicamente el equipo manda sobre el
            // Excel histórico: esos 5 campos no se pisan (el resto de la fila sí se actualiza).
            if ($asset->estaValidadoFisicamente()) {
                $atributos = Arr::except($atributos, Asset::CAMPOS_FICHA_TECNICA);
                $this->summary['assets_validados_respetados']++;
            }

            $asset->update($atributos);
            $this->touchedAssetIds[$asset->id] = true;
            $this->summary['assets_actualizados']++;

            // "Fecha de Validación" / "Validado por" reflejan al último que actualizó el activo: si ya hay
            // movimientos en la bitácora de "Validación de Activos", el Excel histórico no los pisa.
            $complianceActualizable = $asset->validationLogs()->exists()
                ? Arr::except($compliance, ['fecha_validacion', 'validado_por_id'])
                : $compliance;

            AssetCompliance::updateOrCreate(['asset_id' => $asset->id], $complianceActualizable);

            if ($empleadoId !== null) {
                $this->reconciliarAsignacion($asset, $empleadoId, $this->nullableString($get(self::COL_OBSERVACIONES)), $sicFolio, $row, $numeroEmpleado);
            }

            return;
        }

        // El generador de `codigo` solo necesita el `nombre` del tipo (para
        // resolver el slug) — se arma una instancia transitoria en vez de
        // volver a consultar `TipoEquipo` por id. Ver Asset::generateCodigo().
        $asset = Asset::create($atributos + [
            'codigo' => Asset::generateCodigo(new TipoEquipo(['nombre' => $tipoCanonicalNombre])),
            'service_tag' => null,
            'origen_tipo' => 'migracion_historica',
        ]);

        $this->touchedAssetIds[$asset->id] = true;
        $this->summary['assets_creados']++;

        AssetCompliance::firstOrCreate(['asset_id' => $asset->id], $compliance);
        $this->summary['asset_compliances_creados']++;

        if ($empleadoId !== null) {
            $this->crearAsignacion($asset, $empleadoId, $this->nullableString($get(self::COL_OBSERVACIONES)), $sicFolio);
        }
    }

    /** @return array{id:int, origen:string}|null */
    private function findExistingAsset(string $serieKey, ?int $tipoId, ?int $marcaId, ?int $modeloId, ?string $host, string $numeroEmpleado): ?array
    {
        if ($serieKey !== '') {
            return $this->serieIndex[$serieKey] ?? null;
        }

        foreach ($this->sinSerieCandidates as $candidate) {
            if (isset($this->touchedAssetIds[$candidate['id']])) {
                continue;
            }

            if ($candidate['tipo'] === $tipoId
                && $candidate['marca'] === $marcaId
                && $candidate['modelo'] === $modeloId
                && ($candidate['host'] ?? null) === $host
                && $candidate['empleado'] === $numeroEmpleado) {
                return ['id' => $candidate['id'], 'origen' => 'migracion_historica'];
            }
        }

        return null;
    }

    private function crearAsignacion(Asset $asset, int $empleadoId, ?string $observaciones, ?string $sicFolio): void
    {
        AssetAssignment::create([
            'asset_id' => $asset->id,
            'empleado_id' => $empleadoId,
            'fecha_asignacion' => null,
            'fecha_devolucion' => null,
            'observaciones' => $observaciones,
            // Solo si el folio ya existe como requisición de EBS; sin liga a línea
            // (cobertura "por ligar" hasta que se ligue desde Asignación de Activo).
            'sic_folio' => $sicFolio,
        ]);

        $this->summary['asset_assignments_creados']++;
    }

    /**
     * Asignación vigente vs. Excel: mismo empleado → solo completa folio /
     * observaciones faltantes; otro empleado → cierra la vigente (devolución
     * hoy) y abre la nueva. Sin empleado en el Excel no se toca nada.
     */
    private function reconciliarAsignacion(Asset $asset, int $empleadoId, ?string $observaciones, ?string $sicFolio, int $row, string $numeroEmpleado): void
    {
        $vigentes = AssetAssignment::query()->where('asset_id', $asset->id)->whereNull('fecha_devolucion')->orderByDesc('id')->get();
        $actual = $vigentes->first();

        if ($actual && (int) $actual->empleado_id === $empleadoId) {
            $cambios = [];

            if ($sicFolio !== null && $actual->sic_folio === null) {
                $cambios['sic_folio'] = $sicFolio;
            }

            if ($observaciones !== null && $actual->observaciones !== $observaciones) {
                $cambios['observaciones'] = $observaciones;
            }

            if ($cambios !== []) {
                $actual->update($cambios);
            }

            return;
        }

        foreach ($vigentes as $vigente) {
            $vigente->update(['fecha_devolucion' => HoraLocal::hoy()->toDateString()]);
        }

        if ($vigentes->isNotEmpty()) {
            $this->summary['asignaciones_reasignadas']++;
            $this->report['reasignaciones'][] = [
                'fila_excel' => $this->ref($row),
                'codigo' => $asset->codigo,
                'numero_serie' => $asset->numero_serie,
                'empleado_anterior' => (string) $actual->empleado?->numero_empleado,
                'empleado_nuevo' => $numeroEmpleado,
            ];
        }

        $this->crearAsignacion($asset, $empleadoId, $observaciones, $sicFolio);
    }

    /**
     * Folio de SIC de la "Nota Adquisición" ("SIC 5517 | REMISION JI440"). Solo
     * se guarda si coincide con una requisición de EBS ya importada (no hay SIC
     * locales que crear); con varios folios en la fila gana el primero que
     * exista. El resto queda únicamente en `nota_adquisicion_original`.
     */
    private function resolveSicFolio(?string $nota, int $row, string $numeroEmpleado): ?string
    {
        if ($nota === null || ! preg_match_all('/SIC\s*[#:\-]?\s*(\d{3,6})/i', $nota, $m)) {
            return null;
        }

        $folios = array_values(array_unique($m[1]));

        foreach ($folios as $folio) {
            if (isset($this->ebsCodes[$folio])) {
                $this->summary['sic_folios_ligados']++;

                return $folio;
            }
        }

        $this->summary['sic_folios_no_encontrados']++;
        $this->report['sic_no_encontrados'][] = [
            'fila_excel' => $this->ref($row),
            'numero_empleado' => $numeroEmpleado,
            'folios' => implode(', ', $folios),
        ];

        return null;
    }

    private function registrarEmpleadoNoNumerico(int $row, string $valor, string $nombre, string $correo, string $serie, string $tipo, string $ubicacion): void
    {
        $this->summary['filas_empleado_no_numerico']++;
        $this->report['empleado_no_numerico'][] = [
            'fila_excel' => $this->ref($row),
            'valor' => $valor,
            'clasificacion' => in_array(mb_strtolower($valor, 'UTF-8'), self::PLACEHOLDERS_ESTADO, true)
                ? 'estado del equipo'
                : 'revisar (¿persona sin número?)',
            'nombre' => $nombre,
            'correo' => $correo,
            'numero_serie' => $serie,
            'tipo' => $tipo,
            'ubicacion' => $ubicacion,
        ];
    }

    /**
     * Altas de stock: equipos de las hojas "Stock" que no están en Activos ni
     * en la base (por serie). Se crean en_stock, sin asignación.
     */
    private function importStockSheets(): void
    {
        if ($this->workbook === null) {
            return;
        }

        foreach (self::STOCK_SHEETS as $sheetName => $layout) {
            $sheet = $this->workbook->getSheetByName($sheetName);

            if (! $sheet) {
                continue;
            }

            $last = min($sheet->getHighestRow(), self::STOCK_ROW_CAP);

            for ($row = $layout['first']; $row <= $last; $row++) {
                try {
                    $this->processStockRow($sheet, $sheetName, $layout['cols'], $row);
                } catch (Throwable $e) {
                    $this->summary['filas_con_error']++;
                    $this->report['errores_fila'][] = [
                        'fila_excel' => $sheetName.' fila '.$row,
                        'numero_empleado' => '',
                        'error' => $e->getMessage(),
                    ];
                }
            }
        }
    }

    private function processStockRow(Worksheet $sheet, string $sheetName, array $cols, int $row): void
    {
        $get = function (string $key) use ($sheet, $cols, $row): string {
            if (! isset($cols[$key])) {
                return '';
            }

            return $this->clean($sheet->getCell($cols[$key].$row)->getValue());
        };

        $serieKey = $this->normSerie($get('serie'));

        if ($serieKey === '' || isset($this->seriesActivos[$serieKey]) || isset($this->serieIndex[$serieKey]) || isset($this->seriesVistas[$serieKey])) {
            return;
        }

        $tipoRaw = $get('tipo');

        if ($tipoRaw === '') {
            $this->report['sin_tipo_equipo'][] = [
                'fila_excel' => $sheetName.' fila '.$row,
                'numero_empleado' => '',
                'numero_serie' => $get('serie'),
            ];

            return;
        }

        if (isset($this->seriesOtrasHojas[$serieKey])) {
            // Ya está en "Otros Activos" o "Pendientes": no se importa aún, tampoco como stock.
            $this->summary['stock_omitido_otras_hojas']++;
            $this->report['stock_omitido'][] = [
                'hoja' => $sheetName,
                'fila_excel' => $row,
                'numero_serie' => $get('serie'),
            ];

            return;
        }

        $this->seriesVistas[$serieKey] = true;

        [$tipoEquipoId, $tipoNombre] = $this->resolveTipoEquipo($tipoRaw);
        $marcaId = $this->resolveSimpleCatalog(Marca::class, $get('marca'), $this->marcaCache, 'marcas');
        $modeloId = $this->resolveModelo($marcaId, $get('modelo'), $row, $sheetName);

        $sistemaOperativoId = $this->resolveSpecCatalog(SistemaOperativo::class, $this->spec($get('so')), $this->sistemaOperativoCache, 'sistemas_operativos', FormatoEspecificacion::SISTEMA_OPERATIVO);
        $procesadorId = $this->resolveSpecCatalog(Procesador::class, $this->spec($get('proc')), $this->procesadorCache, 'procesadores', FormatoEspecificacion::PROCESADOR);
        $ramId = $this->resolveSpecCatalog(Ram::class, $this->spec($get('ram')), $this->ramCache, 'rams', FormatoEspecificacion::RAM);
        $almacenamientoId = $this->resolveSpecCatalog(Almacenamiento::class, $this->spec($get('disco')), $this->almacenamientoCache, 'almacenamientos', FormatoEspecificacion::ALMACENAMIENTO);
        $tipoDiscoId = $this->resolveTipoDisco($get('disco'));

        $asset = Asset::create([
            'codigo' => Asset::generateCodigo(new TipoEquipo(['nombre' => $tipoNombre])),
            'tipo_equipo_id' => $tipoEquipoId,
            'marca_id' => $marcaId,
            'modelo_id' => $modeloId,
            'procesador_id' => $procesadorId,
            'ram_id' => $ramId,
            'almacenamiento_id' => $almacenamientoId,
            'tipo_disco_id' => $tipoDiscoId,
            'sistema_operativo_id' => $sistemaOperativoId,
            'numero_serie' => $this->nullableString($get('serie')),
            'especificaciones' => [
                'hostname' => $this->nullableString($get('host')),
                'mac_wifi' => $this->nullableString($get('wifi')),
                'mac_ethernet' => $this->nullableString($get('eth')),
                'generacion' => $this->nullableString($get('gen')),
                'observaciones_stock' => $this->nullableString($get('obs')),
            ],
            'origen_tipo' => 'migracion_historica',
            'fecha_alta_stock' => $this->parseExcelDate($get('adq')),
            'estatus_id' => $this->estatusIdByCodigo['en_stock'],
            'nota_adquisicion_original' => $this->nullableString($get('nota')),
        ]);

        AssetCompliance::firstOrCreate(['asset_id' => $asset->id]);

        $this->summary['stock_creados']++;
        $this->report['stock_creado'][] = [
            'hoja' => $sheetName,
            'fila_excel' => $row,
            'codigo' => $asset->codigo,
            'numero_serie' => $asset->numero_serie,
            'tipo' => $tipoNombre,
            'nota' => $asset->nota_adquisicion_original,
        ];
    }

    private function resolveJerarquia(): void
    {
        if ($this->jerarquiaRaw === []) {
            return;
        }

        $normalizedNameToIds = [];
        $idToNumero = [];

        Empleado::query()->select(['id', 'numero_empleado', 'nombre'])
            ->orderBy('id')
            ->chunk(500, function ($chunk) use (&$normalizedNameToIds, &$idToNumero): void {
                foreach ($chunk as $empleado) {
                    $key = Empleado::normalizarNombre($empleado->nombre);
                    $normalizedNameToIds[$key][] = $empleado->id;
                    $idToNumero[$empleado->id] = $empleado->numero_empleado;
                }
            });

        $fields = [
            'jefe' => 'jefe_inmediato_id',
            'director' => 'director_id',
            'director_ejecutivo' => 'director_ejecutivo_id',
        ];

        foreach ($this->jerarquiaRaw as $numeroEmpleadoKey => $data) {
            // PHP castea automáticamente claves de array numérico-string
            // (ej. "1003") a int — se vuelve a forzar string aquí para que el
            // reporte de reconciliación sea consistente con el resto de las
            // columnas "número de empleado" (siempre texto, ya que también
            // puede traer valores no numéricos como "no aplica").
            $numeroEmpleado = (string) $numeroEmpleadoKey;
            $updates = [];

            foreach ($fields as $rawKey => $column) {
                $rawName = trim($data[$rawKey]);

                if ($rawName === '') {
                    continue;
                }

                $key = Empleado::normalizarNombre($rawName);

                // Un alias de la hoja de directivos manda sobre la coincidencia por nombre.
                $candidates = isset($this->aliasEmpleado[$key])
                    ? [$this->aliasEmpleado[$key]]
                    : ($normalizedNameToIds[$key] ?? []);

                if (count($candidates) === 1) {
                    $updates[$column] = $candidates[0];
                    $this->referenciados[$candidates[0]][$rawKey] = true;

                    continue;
                }

                $motivo = $candidates === [] ? 'no_encontrado' : 'ambiguo';
                $this->summary['jerarquia_no_resuelta']++;
                $this->report['jerarquia_no_resuelta'][] = [
                    'numero_empleado' => $numeroEmpleado,
                    'nombre' => $data['nombre'],
                    'campo' => $rawKey,
                    'valor_original' => $rawName,
                    'motivo' => $motivo,
                    'candidatos' => $motivo === 'ambiguo'
                        ? implode(', ', array_map(fn ($id) => $idToNumero[$id] ?? (string) $id, $candidates))
                        : '',
                ];
            }

            if ($updates !== []) {
                Empleado::whereKey($data['empleado_id'])->update($updates);
            }
        }
    }

    /**
     * Quien llega con número real y ya existía como provisional (mismo nombre)
     * conserva su registro: se le cambia el número, no se duplica la persona.
     */
    private function promoverProvisional(string $numeroReal, string $nombre): void
    {
        if ($this->provisionalesPorNombre === [] || Empleado::esNumeroProvisional($numeroReal) || $nombre === '') {
            return;
        }

        if (Empleado::where('numero_empleado', $numeroReal)->exists()) {
            return;
        }

        $key = Empleado::normalizarNombre($nombre);
        $ids = $this->provisionalesPorNombre[$key] ?? [];

        if (count($ids) !== 1) {
            return;
        }

        $empleado = Empleado::find($ids[0]);

        if (! $empleado || ! $empleado->esProvisional()) {
            return;
        }

        $anterior = $empleado->numero_empleado;
        $empleado->update(['numero_empleado' => $numeroReal]);
        unset($this->provisionalesPorNombre[$key]);

        $this->summary['provisionales_promovidos']++;
        $this->report['promociones'][] = [
            'nombre' => $empleado->nombre,
            'numero_anterior' => $anterior,
            'numero_nuevo' => $numeroReal,
        ];
    }

    /**
     * Crea / actualiza a los directores y jefes-gerentes de la hoja curada
     * "Directores y Gerentes". Sin número de empleado reciben uno provisional
     * (999001, 999002...). Cada nombre y variante queda como alias para
     * resolver la jerarquía de las demás filas.
     */
    private function importDirectivos(): void
    {
        if ($this->directivosRows === []) {
            return;
        }

        $porNombre = [];

        foreach (Empleado::query()->get(['id', 'nombre']) as $existente) {
            $porNombre[Empleado::normalizarNombre($existente->nombre)][] = $existente->id;
        }

        $proximo = (int) Empleado::siguienteNumeroProvisional();

        foreach ($this->directivosRows as $fila) {
            $nombres = array_values(array_unique(array_filter(array_map(
                fn ($n) => Empleado::normalizarNombre($n),
                array_merge([$fila['nombre']], $fila['variantes'])
            ))));

            if ($fila['nivel'] === null) {
                $this->noCreado($fila, 'Nivel no reconocido: "'.$fila['nivel_raw'].'" (usa Director Ejecutivo, Director o Jefe / Gerente); se omitió la fila');

                continue;
            }

            $empleado = null;

            if ($fila['numero'] !== '') {
                $empleado = Empleado::where('numero_empleado', $fila['numero'])->first();
            } else {
                $ids = [];

                foreach ($nombres as $nombreNormalizado) {
                    foreach ($porNombre[$nombreNormalizado] ?? [] as $id) {
                        $ids[$id] = true;
                    }
                }

                if (count($ids) > 1) {
                    $this->noCreado($fila, 'Ambiguo: hay '.count($ids).' empleados con ese nombre o sus variantes; indica el número de empleado en la columna C');

                    continue;
                }

                if (count($ids) === 1) {
                    $empleado = Empleado::find(array_key_first($ids));
                }
            }

            $creado = false;

            if (! $empleado) {
                $numero = $fila['numero'] !== '' ? $fila['numero'] : (string) $proximo++;
                $empleado = Empleado::create(['numero_empleado' => $numero, 'nombre' => $fila['nombre'], 'activo' => true]);
                $porNombre[Empleado::normalizarNombre($fila['nombre'])][] = $empleado->id;
                $creado = true;
            }

            $cambios = ['nivel_jerarquico' => $fila['nivel']];

            if ($empleado->puesto_id === null && $fila['puesto'] !== '') {
                $cambios['puesto_id'] = $this->resolveSimpleCatalog(Puesto::class, $fila['puesto'], $this->puestoCache, 'puestos');
            }

            if ($empleado->area_id === null && $fila['area'] !== '') {
                $cambios['area_id'] = $this->resolveSimpleCatalog(Area::class, $fila['area'], $this->areaCache, 'areas');
            }

            if ($empleado->correo === null && $fila['correo'] !== '') {
                $cambios['correo'] = $fila['correo'];
            }

            if ($empleado->empresa_id === null && $fila['empresa'] !== '') {
                $empresa = Empresa::where('razon_social', $fila['empresa'])->orWhere('nombre_comercial', $fila['empresa'])->first();

                if ($empresa) {
                    $cambios['empresa_id'] = $empresa->id;
                } else {
                    $this->noCreado($fila, 'Empresa "'.$fila['empresa'].'" no existe en el catálogo; se dejó sin empresa (la persona sí se importó)', false);
                }
            }

            $empleado->update($cambios);
            $this->nivelExplicito[$empleado->id] = true;

            foreach ($nombres as $nombreNormalizado) {
                $this->aliasEmpleado[$nombreNormalizado] = $empleado->id;
            }

            if ($creado) {
                $this->summary['directivos_creados']++;
                $this->report['directivos_creados'][] = [
                    'nombre' => $empleado->nombre,
                    'numero_empleado' => $empleado->numero_empleado,
                    'nivel' => Empleado::NIVELES[$fila['nivel']],
                    'variantes' => implode(' | ', $fila['variantes']),
                ];
            } else {
                $this->summary['directivos_actualizados']++;
            }
        }
    }

    private function noCreado(array $fila, string $motivo, bool $cuenta = true): void
    {
        if ($cuenta) {
            $this->summary['directivos_no_creados']++;
        }

        $this->report['directivos_no_creados'][] = [
            'fila_hoja' => $fila['fila'],
            'nombre' => $fila['nombre'],
            'motivo' => $motivo,
        ];
    }

    /**
     * Quien la jerarquía referencia y no tiene nivel (ni lo fijó la hoja de
     * directivos) lo recibe según el rol más alto con el que aparece. Nunca
     * pisa un nivel ya capturado (a mano o en una corrida anterior).
     */
    private function derivarNiveles(): void
    {
        $prioridad = [
            'director_ejecutivo' => Empleado::NIVEL_DIRECTOR_EJECUTIVO,
            'director' => Empleado::NIVEL_DIRECTOR,
            'jefe' => Empleado::NIVEL_JEFE_GERENTE,
        ];

        foreach ($this->referenciados as $id => $roles) {
            if (isset($this->nivelExplicito[$id])) {
                continue;
            }

            foreach ($prioridad as $rol => $nivel) {
                if (isset($roles[$rol])) {
                    $this->summary['niveles_derivados'] += Empleado::whereKey($id)->whereNull('nivel_jerarquico')->update(['nivel_jerarquico' => $nivel]);

                    break;
                }
            }
        }
    }

    /**
     * Caché de un catálogo de especificaciones indexada por clave normalizada
     * (`ClaveCatalogo`), no por el texto exacto: así "16.00 Gb" encuentra el "16 GB"
     * que quedó como valor canónico tras fusionar duplicados.
     *
     * @param  class-string  $modelClass
     * @return array<string, int>
     */
    private function cacheEspecificacion(string $modelClass, string $catalogo): array
    {
        $cache = [];

        foreach ($modelClass::query()->orderBy('id')->get(['id', 'nombre']) as $fila) {
            // La clave sale del nombre ya con formato estándar: un valor que aún no se haya normalizado
            // en el catálogo ("4.00 Gb") se reconoce igual que su versión bonita ("4 GB").
            $cache[ClaveCatalogo::de(FormatoEspecificacion::visible($catalogo, $fila->nombre))] ??= $fila->id;
        }

        return $cache;
    }

    /** Igual que `resolveSimpleCatalog`, pero reutiliza la variante equivalente que ya exista (ver `ClaveCatalogo`). */
    private function resolveSpecCatalog(string $modelClass, string $raw, array &$cache, string $summaryKey, string $catalogo): ?int
    {
        if ($raw === '') {
            return null;
        }

        // Los valores nuevos se dan de alta con el nombre uniforme ("4.00 Gb" → "4 GB"), ver FormatoEspecificacion.
        $nombre = FormatoEspecificacion::visible($catalogo, $raw);
        $clave = ClaveCatalogo::de($nombre);

        if (isset($cache[$clave])) {
            return $cache[$clave];
        }

        $model = $modelClass::firstOrCreate(['nombre' => $nombre]);

        if ($model->wasRecentlyCreated) {
            $this->summary['catalogos_creados'][$summaryKey]++;
        }

        return $cache[$clave] = $model->id;
    }

    /** "N/A", "No aplica", "Por validar"... no son un valor: se tratan como vacío (se asigna al validar). */
    private function spec(string $raw): string
    {
        return EspecificacionVacia::limpiar($raw) ?? '';
    }

    /** Tipo de disco deducido del texto de capacidad ("256 Gb SSD" → SSD); null si el texto no lo dice. */
    private function resolveTipoDisco(string $textoDisco): ?int
    {
        $nombre = TipoDisco::detectar($textoDisco);

        if ($nombre === null) {
            return null;
        }

        if (isset($this->tipoDiscoCache[$nombre])) {
            return $this->tipoDiscoCache[$nombre];
        }

        $tipo = TipoDisco::firstOrCreate(['nombre' => $nombre]);

        if ($tipo->wasRecentlyCreated) {
            $this->summary['catalogos_creados']['tipos_disco']++;
        }

        return $this->tipoDiscoCache[$nombre] = $tipo->id;
    }

    private function resolveSimpleCatalog(string $modelClass, string $raw, array &$cache, string $summaryKey): ?int
    {
        if ($raw === '') {
            return null;
        }

        if (array_key_exists($raw, $cache)) {
            return $cache[$raw];
        }

        $model = $modelClass::firstOrCreate(['nombre' => $raw]);

        if ($model->wasRecentlyCreated) {
            $this->summary['catalogos_creados'][$summaryKey]++;
        }

        return $cache[$raw] = $model->id;
    }

    private function resolveEmpresa(string $rawRazonSocial, string $rawNombreComercial): ?int
    {
        if ($rawRazonSocial === '' && $rawNombreComercial === '') {
            return null;
        }

        // K ("Nombre Completo de la empresa") es la clave preferida; si viene
        // vacía (10 filas en el archivo real) se usa L como razón social.
        $key = $rawRazonSocial !== '' ? $rawRazonSocial : $rawNombreComercial;

        if (isset($this->empresaCache[$key])) {
            return $this->empresaCache[$key];
        }

        $empresa = Empresa::firstOrCreate(
            ['razon_social' => $key],
            // nombre_comercial es NOT NULL en el esquema; si L viene vacía se
            // repite la razón social (1 fila en el archivo real).
            ['nombre_comercial' => $rawNombreComercial !== '' ? $rawNombreComercial : $key]
        );

        if ($empresa->wasRecentlyCreated) {
            $this->summary['catalogos_creados']['empresas']++;
        }

        return $this->empresaCache[$key] = $empresa->id;
    }

    private function resolveProveedor(string $raw): ?int
    {
        if ($raw === '') {
            return null;
        }

        if (isset($this->proveedorCache[$raw])) {
            return $this->proveedorCache[$raw];
        }

        $proveedor = Proveedor::firstOrCreate(
            ['razon_social' => $raw],
            ['nombre_comercial' => $raw]
        );

        if ($proveedor->wasRecentlyCreated) {
            $this->summary['catalogos_creados']['proveedores']++;
        }

        return $this->proveedorCache[$raw] = $proveedor->id;
    }

    private function resolveModelo(?int $marcaId, string $rawModelo, int $row, string $numeroEmpleado): ?int
    {
        if ($rawModelo === '') {
            return null;
        }

        if ($marcaId === null) {
            $this->summary['modelos_omitidos_por_marca']++;
            $this->report['modelos_omitidos'][] = [
                'fila_excel' => $this->ref($row),
                'numero_empleado' => $numeroEmpleado,
                'modelo' => $rawModelo,
            ];

            return null;
        }

        $cacheKey = $marcaId.'|'.$rawModelo;

        if (isset($this->modeloCache[$cacheKey])) {
            return $this->modeloCache[$cacheKey];
        }

        $modelo = Modelo::firstOrCreate(['nombre' => $rawModelo, 'marca_id' => $marcaId]);

        if ($modelo->wasRecentlyCreated) {
            $this->summary['catalogos_creados']['modelos']++;
        }

        return $this->modeloCache[$cacheKey] = $modelo->id;
    }

    private function resolveTipoEquipo(string $raw): array
    {
        // Primero la homologación a los 3 tipos canónicos: en una base que ya
        // trae tipos importados antes (con otra grafía: "MONITOR", "Prtátil"...)
        // el caché por texto crudo devolvería el tipo viejo fuera de alcance.
        $canonical = $this->canonicalTipoKey($raw);

        if (isset(self::TIPO_HOMOLOGACION[$canonical])) {
            $target = self::TIPO_HOMOLOGACION[$canonical];

            if (isset($this->tipoCanonicalCache[$target['nombre']])) {
                return $this->tipoCanonicalCache[$target['nombre']];
            }

            $tipo = TipoEquipo::firstOrCreate(
                ['nombre' => $target['nombre']],
                ['en_alcance' => $target['en_alcance']]
            );

            // La BD compara sin distinguir mayúsculas: "Monitor" encuentra un
            // "MONITOR" importado antes (fuera de alcance). Se deja con el
            // nombre canónico y dentro del alcance, como un tipo recién creado.
            $cambios = [];

            if ($tipo->nombre !== $target['nombre']) {
                $cambios['nombre'] = $target['nombre'];
            }

            if ($target['en_alcance'] && ! $tipo->en_alcance) {
                $cambios['en_alcance'] = true;
            }

            if ($cambios !== []) {
                $tipo->update($cambios);
            }

            if ($tipo->wasRecentlyCreated) {
                $this->summary['catalogos_creados']['tipos_equipo']++;
            }

            return $this->tipoCanonicalCache[$target['nombre']] = [$tipo->id, $tipo->nombre];
        }

        if (isset($this->tipoEquipoCache[$raw])) {
            return [$this->tipoEquipoCache[$raw]['id'], $this->tipoEquipoCache[$raw]['nombre']];
        }

        // Fuera de alcance: se migra tal cual (de solo consulta). Las grafías
        // conocidas de Laptop/PC/Monitor ya se homologaron arriba
        // (TIPO_VARIANTES) — ver docs/gestionti-progreso.md.
        $tipo = TipoEquipo::firstOrCreate(
            ['nombre' => $raw],
            ['en_alcance' => false]
        );

        if ($tipo->wasRecentlyCreated) {
            $this->summary['catalogos_creados']['tipos_equipo']++;
        }

        $this->tipoEquipoCache[$raw] = ['id' => $tipo->id, 'nombre' => $tipo->nombre];

        return [$tipo->id, $tipo->nombre];
    }

    private function canonicalTipoKey(string $raw): string
    {
        $variant = mb_strtolower(Str::ascii($raw));

        return self::TIPO_VARIANTES[$variant] ?? $raw;
    }

    private function resolveEstatus(string $raw, int $row, string $numeroEmpleado): int
    {
        $normalized = mb_strtolower($raw, 'UTF-8');
        $normalizedAscii = mb_strtolower(Str::ascii($raw));

        $codigo = self::ESTATUS_HOMOLOGACION[$normalized] ?? self::ESTATUS_HOMOLOGACION[$normalizedAscii] ?? null;

        if ($codigo === null) {
            $codigo = 'sin_estatus';
            $this->summary['estatus_no_mapeados']++;
            $this->report['estatus_no_mapeados'][] = [
                'fila_excel' => $this->ref($row),
                'numero_empleado' => $numeroEmpleado,
                'valor_original' => $raw !== '' ? $raw : '(vacío)',
            ];
        }

        return $this->estatusId($codigo);
    }

    /** Id del estatus; crea `prestamo` / `sin_estatus` si aún no existen en el catálogo. */
    private function estatusId(string $codigo): int
    {
        if (! isset($this->estatusIdByCodigo[$codigo]) && isset(self::ESTATUS_EXTRA[$codigo])) {
            $this->estatusIdByCodigo[$codigo] = EstatusActivo::firstOrCreate(
                ['codigo' => $codigo],
                ['nombre' => self::ESTATUS_EXTRA[$codigo]]
            )->id;
        }

        return $this->estatusIdByCodigo[$codigo];
    }

    private function parseTriStateBool(string $raw): ?bool
    {
        $normalized = mb_strtolower(trim($raw), 'UTF-8');

        return match (true) {
            in_array($normalized, ['si', 'sí'], true) => true,
            $normalized === 'no' => false,
            default => null,
        };
    }

    private function parseExcelDate(string $raw): ?string
    {
        if ($raw === '' || ! is_numeric($raw)) {
            return null;
        }

        try {
            return ExcelDate::excelToDateTimeObject((float) $raw)->format('Y-m-d');
        } catch (Throwable) {
            return null;
        }
    }

    private function nullableString(string $value): ?string
    {
        return $value === '' ? null : $value;
    }

    private function writeReport(string $path): void
    {
        $dir = dirname($path);

        if (! is_dir($dir)) {
            mkdir($dir, 0755, true);
        }

        $spreadsheet = new Spreadsheet();
        $spreadsheet->removeSheetByIndex(0);

        $this->fillResumenSheet($spreadsheet->createSheet()->setTitle('Resumen'));

        $this->fillListSheet(
            $spreadsheet->createSheet()->setTitle('Jerarquia no resuelta'),
            ['Número de empleado', 'Nombre', 'Campo', 'Valor original', 'Motivo', 'Candidatos (núm. empleado)'],
            array_map(fn ($r) => [$r['numero_empleado'], $r['nombre'], $r['campo'], $r['valor_original'], $r['motivo'], $r['candidatos']], $this->report['jerarquia_no_resuelta'])
        );

        $this->fillListSheet(
            $spreadsheet->createSheet()->setTitle('Modelos omitidos'),
            ['Fila Excel', 'Número de empleado', 'Modelo (sin marca)'],
            array_map(fn ($r) => [$r['fila_excel'], $r['numero_empleado'], $r['modelo']], $this->report['modelos_omitidos'])
        );

        $this->fillListSheet(
            $spreadsheet->createSheet()->setTitle('Estatus no mapeados'),
            ['Fila Excel', 'Número de empleado', 'Valor original'],
            array_map(fn ($r) => [$r['fila_excel'], $r['numero_empleado'], $r['valor_original']], $this->report['estatus_no_mapeados'])
        );

        $this->fillListSheet(
            $spreadsheet->createSheet()->setTitle('Filas sin empleado'),
            ['Fila Excel', 'Nombre', 'Número de serie'],
            array_map(fn ($r) => [$r['fila_excel'], $r['nombre'], $r['numero_serie']], $this->report['sin_numero_empleado'])
        );

        $this->fillListSheet(
            $spreadsheet->createSheet()->setTitle('Filas sin tipo equipo'),
            ['Fila Excel', 'Número de empleado', 'Número de serie'],
            array_map(fn ($r) => [$r['fila_excel'], $r['numero_empleado'], $r['numero_serie']], $this->report['sin_tipo_equipo'])
        );

        $this->fillListSheet(
            $spreadsheet->createSheet()->setTitle('Errores inesperados'),
            ['Fila Excel', 'Número de empleado', 'Error'],
            array_map(fn ($r) => [$r['fila_excel'], $r['numero_empleado'], $r['error']], $this->report['errores_fila'])
        );

        $this->fillListSheet(
            $spreadsheet->createSheet()->setTitle('Empleado sin numero real'),
            ['Fila Excel', 'Valor en columna A', 'Clasificación', 'Nombre', 'Correo', 'Número de serie', 'Tipo', 'Ubicación'],
            array_map(fn ($r) => [$r['fila_excel'], $r['valor'], $r['clasificacion'], $r['nombre'], $r['correo'], $r['numero_serie'], $r['tipo'], $r['ubicacion']], $this->report['empleado_no_numerico'])
        );

        $this->fillListSheet(
            $spreadsheet->createSheet()->setTitle('Series ya en portal (omitidas)'),
            ['Fila Excel', 'Número de serie', 'Número de empleado', 'Motivo'],
            array_map(fn ($r) => [$r['fila_excel'], $r['numero_serie'], $r['numero_empleado'], $r['motivo']], $this->report['omitidos_portal'])
        );

        $this->fillListSheet(
            $spreadsheet->createSheet()->setTitle('Series repetidas en archivo'),
            ['Fila Excel', 'Número de empleado', 'Número de serie'],
            array_map(fn ($r) => [$r['fila_excel'], $r['numero_empleado'], $r['numero_serie']], $this->report['series_repetidas'])
        );

        $this->fillListSheet(
            $spreadsheet->createSheet()->setTitle('Reasignaciones'),
            ['Fila Excel', 'Código', 'Número de serie', 'Empleado anterior', 'Empleado nuevo'],
            array_map(fn ($r) => [$r['fila_excel'], $r['codigo'], $r['numero_serie'], $r['empleado_anterior'], $r['empleado_nuevo']], $this->report['reasignaciones'])
        );

        $this->fillListSheet(
            $spreadsheet->createSheet()->setTitle('Folios SIC sin EBS'),
            ['Fila Excel', 'Número de empleado', 'Folios en la nota'],
            array_map(fn ($r) => [$r['fila_excel'], $r['numero_empleado'], $r['folios']], $this->report['sic_no_encontrados'])
        );

        $this->fillListSheet(
            $spreadsheet->createSheet()->setTitle('Stock creado'),
            ['Hoja', 'Fila', 'Código', 'Número de serie', 'Tipo', 'Nota adquisición'],
            array_map(fn ($r) => [$r['hoja'], $r['fila_excel'], $r['codigo'], $r['numero_serie'], $r['tipo'], $r['nota']], $this->report['stock_creado'])
        );

        $this->fillListSheet(
            $spreadsheet->createSheet()->setTitle('Directivos creados'),
            ['Nombre', 'Número de empleado', 'Nivel', 'Variantes'],
            array_map(fn ($r) => [$r['nombre'], $r['numero_empleado'], $r['nivel'], $r['variantes']], $this->report['directivos_creados'])
        );

        $this->fillListSheet(
            $spreadsheet->createSheet()->setTitle('Directivos con avisos'),
            ['Fila de la hoja', 'Nombre', 'Aviso'],
            array_map(fn ($r) => [$r['fila_hoja'], $r['nombre'], $r['motivo']], $this->report['directivos_no_creados'])
        );

        $this->fillListSheet(
            $spreadsheet->createSheet()->setTitle('Numeros provisionales'),
            ['Nombre', 'Número provisional anterior', 'Número real'],
            array_map(fn ($r) => [$r['nombre'], $r['numero_anterior'], $r['numero_nuevo']], $this->report['promociones'])
        );

        $this->fillListSheet(
            $spreadsheet->createSheet()->setTitle('Stock ya en otras hojas'),
            ['Hoja', 'Fila', 'Número de serie'],
            array_map(fn ($r) => [$r['hoja'], $r['fila_excel'], $r['numero_serie']], $this->report['stock_omitido'])
        );

        (new XlsxWriter($spreadsheet))->save($path);
    }

    private function fillResumenSheet(Worksheet $sheet): void
    {
        $rows = [
            ['Métrica', 'Valor'],
            ['Filas procesadas', $this->summary['filas_procesadas']],
            ['Filas con error inesperado (omitidas, ver hoja "Errores inesperados")', $this->summary['filas_con_error']],
            ['Filas sin número de empleado (Asset creado sin AssetAssignment)', $this->summary['filas_sin_numero_empleado']],
            ['Filas sin Tipo de Equipo (fila omitida por completo)', $this->summary['filas_sin_tipo_equipo']],
            ['Empleados creados', $this->summary['empleados_creados']],
            ['Empleados actualizados', $this->summary['empleados_actualizados']],
            ['Activos (Asset) creados', $this->summary['assets_creados']],
            ['Monitores tomados de la hoja "Otros Activos"', $this->summary['monitores_de_otros_activos']],
            ['Activos existentes actualizados (por serie)', $this->summary['assets_actualizados']],
            ['Activos validados físicamente (ficha técnica respetada)', $this->summary['assets_validados_respetados']],
            ['Series ya en el portal u otro origen (omitidas)', $this->summary['assets_omitidos_portal']],
            ['Series repetidas dentro del archivo (omitidas)', $this->summary['series_repetidas_archivo']],
            ['Filas sin número de serie', $this->summary['filas_sin_serie']],
            ['Altas de stock (hojas Stock, fuera de Activos)', $this->summary['stock_creados']],
            ['Stock omitido: su serie está en Otros Activos / Pendientes', $this->summary['stock_omitido_otras_hojas']],
            ['Directivos creados desde la hoja "Directores y Gerentes"', $this->summary['directivos_creados']],
            ['Directivos existentes actualizados (nivel, alias)', $this->summary['directivos_actualizados']],
            ['Filas de directivos con aviso (ver hoja)', $this->summary['directivos_no_creados']],
            ['Números provisionales reemplazados por el real', $this->summary['provisionales_promovidos']],
            ['Niveles jerárquicos derivados de la jerarquía', $this->summary['niveles_derivados']],
            ['Registros de compliance creados', $this->summary['asset_compliances_creados']],
            ['Asignaciones (AssetAssignment) creadas', $this->summary['asset_assignments_creados']],
            ['Asignaciones cerradas por cambio de empleado', $this->summary['asignaciones_reasignadas']],
            ['Filas con "empleado" no numérico (ver hoja)', $this->summary['filas_empleado_no_numerico']],
            ['Folios SIC ligados (existen en EBS)', $this->summary['sic_folios_ligados']],
            ['Folios SIC no encontrados en EBS (solo en la nota)', $this->summary['sic_folios_no_encontrados']],
            ['Costos no numéricos (nota costo_adquisicion = null)', $this->summary['costos_no_numericos']],
            ['Estatus vacío o no mapeado (quedan como "Sin estatus")', $this->summary['estatus_no_mapeados']],
            ['Modelos omitidos por falta de Marca', $this->summary['modelos_omitidos_por_marca']],
            ['Campos de jerarquía (jefe/director/director ejecutivo) no resueltos', $this->summary['jerarquia_no_resuelta']],
            ['', ''],
            ['Catálogos creados', ''],
        ];

        foreach ($this->summary['catalogos_creados'] as $catalogo => $cantidad) {
            $rows[] = [$catalogo, $cantidad];
        }

        foreach ($rows as $rowIndex => $rowValues) {
            $this->writeRow($sheet, $rowIndex + 1, $rowValues);
        }

        $sheet->getColumnDimension('A')->setWidth(70);
        $sheet->getColumnDimension('B')->setWidth(15);
        $sheet->getStyle('A1:B1')->getFont()->setBold(true);
    }

    private function fillListSheet(Worksheet $sheet, array $headers, array $rows): void
    {
        $this->writeRow($sheet, 1, $headers);
        $sheet->getStyle('A1:'.Coordinate::stringFromColumnIndex(count($headers)).'1')->getFont()->setBold(true);

        foreach ($rows as $index => $rowValues) {
            $this->writeRow($sheet, $index + 2, $rowValues);
        }

        $lastColumn = Coordinate::stringFromColumnIndex(count($headers));

        foreach (range('A', $lastColumn) as $column) {
            $sheet->getColumnDimension($column)->setWidth(28);
        }
    }

    /**
     * Escribe una fila celda por celda usando `setCellValueExplicit` con tipo
     * STRING forzado para cualquier valor no numérico.
     *
     * Necesario porque varias columnas del Excel histórico (jefe/director,
     * observaciones, etc.) pueden traer texto arrastrado que empieza con "="
     * (ej. fórmulas VLOOKUP copiadas por error desde otras celdas) — el
     * `fromArray()` por defecto de PhpSpreadsheet auto-detecta ese tipo de
     * valores como fórmulas, y al no existir la tabla/rango original en este
     * libro nuevo, el *writer* revienta al guardar. Ver
     * docs/gestionti-progreso.md, sección Fase 2.
     */
    private function writeRow(Worksheet $sheet, int $row, array $values): void
    {
        foreach (array_values($values) as $index => $value) {
            $coordinate = Coordinate::stringFromColumnIndex($index + 1).$row;

            if (is_int($value) || is_float($value)) {
                $sheet->setCellValue($coordinate, $value);
            } else {
                $sheet->setCellValueExplicit($coordinate, (string) $value, DataType::TYPE_STRING);
            }
        }
    }

    private function printSummary(?string $reportPath, bool $rolledBack): void
    {
        $this->newLine();

        if ($rolledBack) {
            $this->info('DRY-RUN completo — no se guardó ningún cambio (transacción revertida).');
        } else {
            $this->info('Importación completada y confirmada en la base de datos.');
        }

        $this->table(['Métrica', 'Valor'], [
            ['Filas procesadas', $this->summary['filas_procesadas']],
            ['Filas con error inesperado (omitidas)', $this->summary['filas_con_error']],
            ['Filas sin número de empleado', $this->summary['filas_sin_numero_empleado']],
            ['Filas sin tipo de equipo', $this->summary['filas_sin_tipo_equipo']],
            ['Empleados creados', $this->summary['empleados_creados']],
            ['Empleados actualizados', $this->summary['empleados_actualizados']],
            ['Activos creados', $this->summary['assets_creados']],
            ['Monitores tomados de "Otros Activos"', $this->summary['monitores_de_otros_activos']],
            ['Activos existentes actualizados', $this->summary['assets_actualizados']],
            ['Activos validados físicamente (ficha técnica respetada)', $this->summary['assets_validados_respetados']],
            ['Series ya en portal/otro origen (omitidas)', $this->summary['assets_omitidos_portal']],
            ['Series repetidas en archivo (omitidas)', $this->summary['series_repetidas_archivo']],
            ['Filas sin número de serie', $this->summary['filas_sin_serie']],
            ['Altas de stock', $this->summary['stock_creados']],
            ['Stock omitido (serie en Otros Activos/Pendientes)', $this->summary['stock_omitido_otras_hojas']],
            ['Directivos creados (hoja Directores y Gerentes)', $this->summary['directivos_creados']],
            ['Directivos existentes actualizados', $this->summary['directivos_actualizados']],
            ['Filas de directivos con aviso', $this->summary['directivos_no_creados']],
            ['Números provisionales promovidos a real', $this->summary['provisionales_promovidos']],
            ['Niveles jerárquicos derivados', $this->summary['niveles_derivados']],
            ['Registros de compliance creados', $this->summary['asset_compliances_creados']],
            ['Asignaciones creadas', $this->summary['asset_assignments_creados']],
            ['Asignaciones cerradas por cambio de empleado', $this->summary['asignaciones_reasignadas']],
            ['Filas con "empleado" no numérico', $this->summary['filas_empleado_no_numerico']],
            ['Folios SIC ligados', $this->summary['sic_folios_ligados']],
            ['Folios SIC no encontrados en EBS', $this->summary['sic_folios_no_encontrados']],
            ['Costos no numéricos (nulos)', $this->summary['costos_no_numericos']],
            ['Estatus vacío o no mapeado ("Sin estatus")', $this->summary['estatus_no_mapeados']],
            ['Modelos omitidos por falta de marca', $this->summary['modelos_omitidos_por_marca']],
            ['Jerarquía no resuelta', $this->summary['jerarquia_no_resuelta']],
        ]);

        $this->table(
            ['Catálogo', 'Registros nuevos'],
            collect($this->summary['catalogos_creados'])->map(fn ($v, $k) => [$k, $v])->values()->all()
        );

        if ($reportPath !== null) {
            $this->info("Reporte de reconciliación: {$reportPath}");
        }
    }
}
