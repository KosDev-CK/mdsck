<?php

namespace Modules\GestionTI\Support\Validacion;

use RuntimeException;

/**
 * Quitar la validación física de un activo solo lo pueden hacer los administradores o
 * los validadores a los que se les concedió ese permiso en el catálogo Validador.
 */
class SinPermisoParaQuitarValidacionException extends RuntimeException
{
    public function __construct(string $mensaje = 'No tienes permiso para quitar validaciones. Solo los administradores o los validadores con ese permiso (Catálogos de Inventario → Validador) pueden hacerlo.')
    {
        parent::__construct($mensaje);
    }
}
