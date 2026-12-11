<?php

namespace Modules\GestionTI\Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Mechanisms\ComponentRegistry;
use Modules\GestionTI\Livewire\Avisos\Historial as AvisosHistorial;
use Modules\GestionTI\Livewire\Avisos\TiposAviso;
use Modules\GestionTI\Livewire\BusquedaGlobal;
use Modules\GestionTI\Livewire\Catalogos\Compras;
use Modules\GestionTI\Livewire\Catalogos\Empleados;
use Modules\GestionTI\Livewire\Catalogos\Inventario;
use Modules\GestionTI\Livewire\Catalogos\Nucleo;
use Modules\GestionTI\Livewire\Configuracion\AlmacenamientoDocumentos;
use Modules\GestionTI\Livewire\Compras\Facturas;
use Modules\GestionTI\Livewire\Compras\Recepciones;
use Modules\GestionTI\Livewire\Compras\EntregasInternas;
use Modules\GestionTI\Livewire\Compras\SolicitudesProveedor;
use Modules\GestionTI\Livewire\Dashboard;
use Modules\GestionTI\Livewire\Inventarios\Asignaciones;
use Modules\GestionTI\Livewire\Inventarios\FichaActivo\Buscar as FichaActivoBuscar;
use Modules\GestionTI\Livewire\Inventarios\FichaActivo\Show as FichaActivoShow;
use Modules\GestionTI\Livewire\Inventarios\Mantenimientos;
use Modules\GestionTI\Livewire\Inventarios\RegistroManual;
use Modules\GestionTI\Livewire\Inventarios\Stock;
use Modules\GestionTI\Livewire\Inventarios\RenovacionTecnologica;
use Modules\GestionTI\Livewire\Inventarios\ValidacionActivos;
use Modules\GestionTI\Livewire\MesaServicio\EbsRequisiciones;
use Modules\GestionTI\Livewire\MesaServicio\SolicitudesSic;
use Modules\GestionTI\Livewire\MesaServicio\Tickets;
use Modules\GestionTI\Livewire\PresupuestoProyectos\Manage as PresupuestoProyectosManage;
use Modules\GestionTI\Livewire\PresupuestoProyectos\Show as PresupuestoProyectosShow;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Ver Modules/FormBuilder/tests/Feature/ComponentRegistrationTest.php para el
 * porqué de este test: Livewire::test() no detecta el bug de resolución de
 * componentes fuera de App\Livewire, así que este test ejercita el registro
 * directamente en vez de confiar en Livewire::test().
 */
class ComponentRegistrationTest extends TestCase
{
    use RefreshDatabase;

    public static function componentProvider(): array
    {
        return [
            ['gestionti.dashboard', Dashboard::class],
            ['gestionti.busqueda-global', BusquedaGlobal::class],
            ['gestionti.catalogos.nucleo', Nucleo::class],
            ['gestionti.catalogos.empleados', Empleados::class],
            ['gestionti.catalogos.compras', Compras::class],
            ['gestionti.catalogos.inventario', Inventario::class],
            ['gestionti.tickets', Tickets::class],
            ['gestionti.solicitudes-sic', SolicitudesSic::class],
            ['gestionti.ebs-requisiciones', EbsRequisiciones::class],
            ['gestionti.solicitudes-proveedor', SolicitudesProveedor::class],
            ['gestionti.entregas-internas', EntregasInternas::class],
            ['gestionti.recepciones', Recepciones::class],
            ['gestionti.facturas', Facturas::class],
            ['gestionti.asignaciones', Asignaciones::class],
            ['gestionti.stock', Stock::class],
            ['gestionti.registro-manual', RegistroManual::class],
            ['gestionti.mantenimientos', Mantenimientos::class],
            ['gestionti.validacion-activos', ValidacionActivos::class],
            ['gestionti.renovacion-tecnologica', RenovacionTecnologica::class],
            ['gestionti.ficha-activo.buscar', FichaActivoBuscar::class],
            ['gestionti.ficha-activo.show', FichaActivoShow::class],
            ['gestionti.presupuesto-proyectos.manage', PresupuestoProyectosManage::class],
            ['gestionti.presupuesto-proyectos.show', PresupuestoProyectosShow::class],
            ['gestionti.avisos.tipos-aviso', TiposAviso::class],
            ['gestionti.avisos.historial', AvisosHistorial::class],
            ['gestionti.configuracion.almacenamiento-documentos', AlmacenamientoDocumentos::class],
        ];
    }

    #[DataProvider('componentProvider')]
    public function test_component_name_resolves_back_to_its_class(string $name, string $expectedClass): void
    {
        $resolved = app(ComponentRegistry::class)->getClass($name);

        $this->assertSame($expectedClass, $resolved);
    }

    /**
     * Red de seguridad: toda pantalla Livewire nueva del módulo debe quedar registrada
     * en `GestionTIServiceProvider`. Si se olvida, la página carga pero CUALQUIER botón
     * responde "This page has expired" (el bug que ya mordió a FormBuilder y a
     * "Validación de Activos"), y `Livewire::test()` no lo detecta.
     */
    public function test_every_livewire_component_of_the_module_is_registered(): void
    {
        $registry = app(ComponentRegistry::class);
        $propiedad = new \ReflectionProperty($registry, 'aliases');
        $propiedad->setAccessible(true);
        $registradas = array_values($propiedad->getValue($registry));

        $raiz = module_path('GestionTI', 'app/Livewire');
        $sinRegistrar = [];

        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($raiz, \FilesystemIterator::SKIP_DOTS)) as $archivo) {
            if ($archivo->getExtension() !== 'php') {
                continue;
            }

            $relativo = str_replace(['/', '\\', '.php'], ['\\', '\\', ''], substr($archivo->getPathname(), strlen($raiz) + 1));
            $clase = 'Modules\\GestionTI\\Livewire\\'.$relativo;

            if (! class_exists($clase) || ! is_subclass_of($clase, \Livewire\Component::class) || (new \ReflectionClass($clase))->isAbstract()) {
                continue;
            }

            if (! in_array($clase, $registradas, true)) {
                $sinRegistrar[] = $clase;
            }
        }

        $this->assertSame([], $sinRegistrar, 'Componentes Livewire sin registrar en GestionTIServiceProvider: '.implode(', ', $sinRegistrar));
    }
}
