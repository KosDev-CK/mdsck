<?php

namespace Modules\GestionTI\Models;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;

/**
 * Una validación / cambio hecho desde "Validación de Activos". Ver
 * `Support\Validacion\RegistradorValidacion`, que es quien la escribe.
 *
 * `cambios` es `[campo => ['campo' => 'Procesador', 'antes' => 'i5'|null, 'despues' => 'i7'|null]]`
 * con los nombres legibles al momento del evento.
 */
class AssetValidationLog extends Model
{
    protected $table = 'asset_validation_logs';

    protected $fillable = [
        'asset_id', 'user_id', 'usuario_nombre', 'validador_id', 'validador_nombre',
        'accion', 'validacion_fisica', 'cambios',
    ];

    protected $casts = [
        'validacion_fisica' => 'boolean',
        'cambios' => 'array',
    ];

    public function asset()
    {
        return $this->belongsTo(Asset::class);
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    public function validador()
    {
        return $this->belongsTo(Validador::class);
    }
}
