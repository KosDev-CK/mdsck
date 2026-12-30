<?php

namespace Modules\GestionTI\Livewire\Inventarios;

use App\Support\HoraLocal;
use Livewire\Attributes\Layout;
use Livewire\Component;
use Modules\GestionTI\Support\Renovacion\ObsolescenciaDataset;

/**
 * Dashboard de Renovación Tecnológica (obsolescencia de hardware) en vivo.
 *
 * El cálculo se hace SIEMPRE contra la BD al abrir la pantalla y en cada clic
 * de "Actualizar" (`datos()`), nunca desde una foto guardada: al validar un
 * activo, cambiar su ficha técnica o asignarlo, el siguiente refresco ya lo
 * refleja. Las reglas de puntaje viven en `ObsolescenciaCalculator`.
 *
 * Los equipos (~3 mil) no son una propiedad pública de Livewire (viajarían en
 * cada request): la vista los pide una vez por `$wire.datos()` y filtra,
 * agrupa y ordena en el navegador, igual que el dashboard original en HTML.
 */
#[Layout('layouts.app')]
class RenovacionTecnologica extends Component
{
    /**
     * @return array{filas: list<array<string, mixed>>, generado: string}
     */
    public function datos(): array
    {
        return [
            'filas' => ObsolescenciaDataset::construir(),
            'generado' => HoraLocal::ahora()->format('d/m/Y H:i'),
        ];
    }

    public function render()
    {
        return view('gestionti::livewire.inventarios.renovacion-tecnologica');
    }
}
