<?php

namespace Modules\GestionTI\Support\Validacion;

use RuntimeException;

/**
 * El usuario con sesión iniciada no está dado de alta (y activo) como Validador, así
 * que no puede validar ni cambiar activos desde "Validación de Activos".
 */
class UsuarioSinValidadorException extends RuntimeException
{
    public function __construct(string $mensaje = 'Tu usuario no está dado de alta como validador. Pide que te den de alta en Catálogos de Inventario → Validador (campo "Usuario del sistema") para poder validar activos.')
    {
        parent::__construct($mensaje);
    }
}
