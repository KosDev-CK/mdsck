<?php

namespace Modules\GestionTI\Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Modules\GestionTI\Models\Almacenamiento;
use Modules\GestionTI\Models\Asset;
use Modules\GestionTI\Models\EstatusActivo;
use Modules\GestionTI\Models\Procesador;
use Modules\GestionTI\Models\Ram;
use Modules\GestionTI\Models\SistemaOperativo;
use Modules\GestionTI\Models\TipoEquipo;
use Modules\GestionTI\Support\FormatoEspecificacion;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class NormalizarCatalogosEspecificacionesTest extends TestCase
{
    use RefreshDatabase;

    private function asset(string $codigo, array $extra = []): Asset
    {
        return Asset::create($extra + [
            'codigo' => $codigo,
            'tipo_equipo_id' => TipoEquipo::firstOrCreate(['nombre' => 'Laptop'])->id,
            'origen_tipo' => 'migracion_historica',
            'estatus_id' => EstatusActivo::firstOrCreate(['codigo' => 'en_stock'], ['nombre' => 'En stock'])->id,
        ]);
    }

    #[DataProvider('formatos')]
    public function test_formato_visible(string $catalogo, string $entrada, string $esperado): void
    {
        $this->assertSame($esperado, FormatoEspecificacion::visible($catalogo, $entrada));
    }

    public static function formatos(): array
    {
        $ram = FormatoEspecificacion::RAM;
        $alm = FormatoEspecificacion::ALMACENAMIENTO;
        $so = FormatoEspecificacion::SISTEMA_OPERATIVO;

        return [
            'ram con decimales' => [$ram, '4.00 Gb', '4 GB'],
            'ram minúsculas' => [$ram, '16 gb', '16 GB'],
            'ram pegado' => [$ram, '8Gb', '8 GB'],
            'ram ya estándar' => [$ram, '12 GB', '12 GB'],
            'disco con tipo' => [$alm, '500 Gb SSD', '500 GB SSD'],
            'disco tipo en paréntesis' => [$alm, '250 Gb (SSD)', '250 GB SSD'],
            'disco tipo en minúsculas' => [$alm, '235 GB ssd', '235 GB SSD'],
            'disco sin tipo' => [$alm, '500 Gb', '500 GB'],
            'disco G suelta' => [$alm, '256 G SSD', '256 GB SSD'],
            'disco terabytes' => [$alm, '2 Tb', '2 TB'],
            'dos discos con separador pegado' => [$alm, '256 Gb SSD |500 Gb', '256 GB SSD | 500 GB'],
            'dos discos sin espacios' => [$alm, '256 Gb SSD| 1000Gb', '256 GB SSD | 1000 GB'],
            'decimal con miles se conserva' => [$alm, '1.500 Gb SSD', '1.500 GB SSD'],
            'typo no se adivina' => [$alm, '512 Gd SSD', '512 Gd SSD'],
            'texto libre se conserva' => [$alm, 'I TERA', 'I TERA'],
            'so con espacio' => [$so, 'W 11', 'W11'],
            'so con versión' => [$so, 'W 8.1', 'W8.1'],
            'so ya estándar' => [$so, 'W10 PRO', 'W10 PRO'],
            'procesador intacto' => [FormatoEspecificacion::PROCESADOR, '  i7 ', 'i7'],
        ];
    }

    public function test_renombra_fusiona_repunta_y_es_idempotente(): void
    {
        $ramFea = Ram::create(['nombre' => '4.00 Gb']);
        $ramOk = Ram::create(['nombre' => '16 GB']);
        $discoParen = Almacenamiento::create(['nombre' => '250 Gb (SSD)']);
        $discoBueno = Almacenamiento::create(['nombre' => '250 Gb SSD']);
        $discoTypo = Almacenamiento::create(['nombre' => '512 Gd SSD']);
        $soFeo = SistemaOperativo::create(['nombre' => 'W 11']);
        $soOk = SistemaOperativo::create(['nombre' => 'W11']);
        $proc = Procesador::create(['nombre' => 'i7']);

        // El valor feo es el MÁS usado en discos: se queda ese registro (renombrado) y el otro se fusiona en él.
        $a1 = $this->asset('A-1', ['ram_id' => $ramFea->id, 'almacenamiento_id' => $discoParen->id, 'sistema_operativo_id' => $soFeo->id, 'procesador_id' => $proc->id]);
        $a2 = $this->asset('A-2', ['ram_id' => $ramOk->id, 'almacenamiento_id' => $discoParen->id, 'sistema_operativo_id' => $soOk->id]);
        $a3 = $this->asset('A-3', ['almacenamiento_id' => $discoBueno->id, 'sistema_operativo_id' => $soOk->id]);
        $a4 = $this->asset('A-4', ['almacenamiento_id' => $discoTypo->id]);

        $this->artisan('gestionti:normalizar-catalogos-especificaciones', ['--dry-run' => true])->assertSuccessful();
        $this->assertSame('4.00 Gb', $ramFea->fresh()->nombre, 'El dry-run no guarda nada.');
        $this->assertNotNull(Almacenamiento::find($discoBueno->id));

        $this->artisan('gestionti:normalizar-catalogos-especificaciones')
            ->expectsOutputToContain('Renombrados: 2 · Fusionados: 2')
            ->expectsOutputToContain('512 Gd SSD')
            ->assertSuccessful();

        // RAM: solo renombra.
        $this->assertSame('4 GB', $ramFea->fresh()->nombre);
        // Almacenamiento: "250 Gb (SSD)" (2 usos) absorbe a "250 Gb SSD" (1 uso) y queda con nombre estándar.
        $this->assertSame('250 GB SSD', $discoParen->fresh()->nombre);
        $this->assertNull(Almacenamiento::find($discoBueno->id));
        $this->assertSame($discoParen->id, $a3->fresh()->almacenamiento_id);
        $this->assertSame($discoParen->id, $a1->fresh()->almacenamiento_id);
        // El typo no se toca (se lista para revisión manual).
        $this->assertSame('512 Gd SSD', $discoTypo->fresh()->nombre);
        $this->assertSame($discoTypo->id, $a4->fresh()->almacenamiento_id);
        // SO: "W 11" (1 uso) se fusiona en "W11" (2 usos), incluyendo las asignaciones.
        $this->assertNull(SistemaOperativo::find($soFeo->id));
        $this->assertSame($soOk->id, $a1->fresh()->sistema_operativo_id);
        $this->assertSame('i7', $proc->fresh()->nombre);

        // Segunda corrida: nada que hacer.
        $this->artisan('gestionti:normalizar-catalogos-especificaciones')
            ->expectsOutputToContain('Renombrados: 0 · Fusionados: 0')
            ->assertSuccessful();
    }
}
