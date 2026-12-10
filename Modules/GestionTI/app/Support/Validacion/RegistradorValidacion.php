<?php

namespace Modules\GestionTI\Support\Validacion;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Modules\GestionTI\Models\Almacenamiento;
use Modules\GestionTI\Models\Asset;
use Modules\GestionTI\Models\AssetCompliance;
use Modules\GestionTI\Models\AssetValidationLog;
use Modules\GestionTI\Models\Procesador;
use Modules\GestionTI\Models\Ram;
use Modules\GestionTI\Models\SistemaOperativo;
use Modules\GestionTI\Models\TipoDisco;
use Modules\GestionTI\Models\Validador;

/**
 * Único punto por el que "Validación de Activos" modifica un activo.
 *
 * Cada cambio o validación hecho por un usuario:
 *  1. actualiza la ficha técnica del activo (y, si se marca, la validación física);
 *  2. deja en `asset_compliances` los campos "Fecha de Validación" (`fecha_validacion`) y
 *     "Validado por" (`validado_por_id`) con la fecha de hoy y el Validador del usuario
 *     logueado: siempre reflejan al ÚLTIMO que actualizó el activo;
 *  3. graba una fila en la bitácora `asset_validation_logs` con el usuario y los cambios
 *     (antes → después, con nombres legibles).
 * Todo en una transacción: o se graba todo o nada.
 */
class RegistradorValidacion
{
    public const ACCION_VALIDACION = 'validacion';

    public const ACCION_CAPTURA = 'captura';

    public const ACCION_LOTE = 'lote';

    public const ACCION_QUITAR_VALIDACION = 'quitar_validacion';

    public const ACCIONES = [
        self::ACCION_VALIDACION => 'Validación física',
        self::ACCION_CAPTURA => 'Captura de datos',
        self::ACCION_LOTE => 'Asignación en bloque',
        self::ACCION_QUITAR_VALIDACION => 'Validación retirada',
    ];

    /** campo del activo => [etiqueta, catálogo] */
    public const CAMPOS = [
        'procesador_id' => ['Procesador', Procesador::class],
        'ram_id' => ['RAM', Ram::class],
        'almacenamiento_id' => ['Almacenamiento', Almacenamiento::class],
        'tipo_disco_id' => ['Tipo de disco', TipoDisco::class],
        'sistema_operativo_id' => ['Sistema operativo', SistemaOperativo::class],
    ];

    /**
     * El Validador (catálogo) que corresponde al usuario: el que ya tenga ese `user_id`
     * o, si todavía no tiene, uno nuevo con su nombre — así "Validado por" siempre queda
     * con el identificador del usuario que validó.
     */
    public function validadorDe(?User $user): ?Validador
    {
        if ($user === null) {
            return null;
        }

        return Validador::firstOrCreate(
            ['user_id' => $user->id],
            ['nombre' => $user->name, 'activo' => true]
        );
    }

    /**
     * @param  array<string, mixed>  $nuevos  campo => id del catálogo (o null / '' para vaciar); solo se tocan los campos presentes
     * @return AssetValidationLog|null  null si no había nada que registrar (sin cambios y sin validar)
     */
    public function registrar(Asset $asset, array $nuevos, string $accion, bool $marcarFisico = false, ?User $user = null): ?AssetValidationLog
    {
        $user ??= auth()->user();
        $quitar = $accion === self::ACCION_QUITAR_VALIDACION;

        $cambios = [];
        $datos = [];

        foreach (self::CAMPOS as $campo => [$etiqueta, $catalogo]) {
            if (! array_key_exists($campo, $nuevos)) {
                continue;
            }

            $despues = ($nuevos[$campo] === '' || $nuevos[$campo] === null) ? null : (int) $nuevos[$campo];
            $antes = $asset->{$campo} === null ? null : (int) $asset->{$campo};

            if ($antes === $despues) {
                continue;
            }

            $datos[$campo] = $despues;
            $cambios[$campo] = [
                'campo' => $etiqueta,
                'antes' => $antes === null ? null : $catalogo::find($antes)?->nombre,
                'despues' => $despues === null ? null : $catalogo::find($despues)?->nombre,
            ];
        }

        if ($cambios === [] && ! $marcarFisico && ! $quitar) {
            return null;
        }

        return DB::transaction(function () use ($asset, $datos, $cambios, $accion, $marcarFisico, $quitar, $user) {
            $validador = $this->validadorDe($user);

            if ($marcarFisico) {
                $datos['validacion_fisica_at'] = now();
                $datos['validacion_fisica_por_user_id'] = $user?->id;
            }

            if ($quitar) {
                $datos['validacion_fisica_at'] = null;
                $datos['validacion_fisica_por_user_id'] = null;
            }

            if ($datos !== []) {
                $asset->update($datos);
            }

            // "Fecha de Validación" / "Validado por": siempre el último que actualizó el activo.
            AssetCompliance::updateOrCreate(
                ['asset_id' => $asset->id],
                ['fecha_validacion' => now()->toDateString(), 'validado_por_id' => $validador?->id]
            );

            return AssetValidationLog::create([
                'asset_id' => $asset->id,
                'user_id' => $user?->id,
                'usuario_nombre' => $user?->name,
                'validador_id' => $validador?->id,
                'validador_nombre' => $validador?->nombre,
                'accion' => $accion,
                'validacion_fisica' => $marcarFisico,
                'cambios' => $cambios === [] ? null : $cambios,
            ]);
        });
    }
}
