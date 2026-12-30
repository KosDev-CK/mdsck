<?php

namespace Modules\GestionTI\Support\Validacion;

use App\Support\HoraLocal;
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
 *     logueado: siempre reflejan al ÚLTIMO que actualizó el activo. Solo puede hacerlo un
 *     usuario que ya esté dado de alta (y activo) como Validador;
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
     * El Validador (catálogo) activo que corresponde al usuario (su `user_id`), o null si
     * no está dado de alta: solo quien ya es validador puede validar. No se crea uno solo.
     */
    public function validadorDe(?User $user): ?Validador
    {
        if ($user === null) {
            return null;
        }

        return Validador::where('user_id', $user->id)->where('activo', true)->first();
    }

    public function puedeValidar(?User $user): bool
    {
        return $this->validadorDe($user) !== null;
    }

    /**
     * Quitar la validación física: solo el rol Administrador o un validador activo al que
     * se le concedió `puede_quitar_validacion` en el catálogo Validador.
     */
    public function puedeQuitarValidacion(?User $user): bool
    {
        if ($user === null) {
            return false;
        }

        return $user->hasRole('Administrador') || ($this->validadorDe($user)?->puede_quitar_validacion === true);
    }

    /**
     * @param  array<string, mixed>  $nuevos  campo => id del catálogo (o null / '' para vaciar); solo se tocan los campos presentes
     * @return AssetValidationLog|null  null si no había nada que registrar (sin cambios y sin validar)
     *
     * @throws UsuarioSinValidadorException si el usuario no está dado de alta (y activo) como Validador
     * @throws SinPermisoParaQuitarValidacionException si intenta quitar una validación sin tener permiso
     */
    public function registrar(Asset $asset, array $nuevos, string $accion, bool $marcarFisico = false, ?User $user = null): ?AssetValidationLog
    {
        $user ??= auth()->user();
        $quitar = $accion === self::ACCION_QUITAR_VALIDACION;

        $validador = $this->validadorDe($user);

        if ($validador === null) {
            throw new UsuarioSinValidadorException();
        }

        if ($quitar && ! $this->puedeQuitarValidacion($user)) {
            throw new SinPermisoParaQuitarValidacionException();
        }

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

        return DB::transaction(function () use ($asset, $datos, $cambios, $accion, $marcarFisico, $quitar, $user, $validador) {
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
                ['fecha_validacion' => HoraLocal::hoy()->toDateString(), 'validado_por_id' => $validador->id]
            );

            return AssetValidationLog::create([
                'asset_id' => $asset->id,
                'user_id' => $user?->id,
                'usuario_nombre' => $user?->name,
                'validador_id' => $validador->id,
                'validador_nombre' => $validador->nombre,
                'accion' => $accion,
                'validacion_fisica' => $marcarFisico,
                'cambios' => $cambios === [] ? null : $cambios,
            ]);
        });
    }
}
