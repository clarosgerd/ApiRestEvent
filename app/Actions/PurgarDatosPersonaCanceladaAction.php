<?php

namespace App\Actions;

use App\Models\Evento;
use App\Models\Participante;
use App\Models\Registration;
use App\Support\RespaldoParticipantes;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Purgar datos de Persona/Participante en inscripciones canceladas
 * (01/09/2026) — ver PLAN-PURGAR-DATOS-PERSONA-CANCELADA-01092026.md.
 * Pedido del usuario: cuando una inscripción termina `cancelled` (nunca
 * se completó el pago) y el organizador NO quiere retener esos datos
 * personales para ese evento (`eventos.mantener_datos_persona = false`),
 * se borra tanto el `Participante` de esa inscripción como la cuenta
 * `Persona` asociada.
 *
 * Se dispara SOLO al pasar a `cancelled` (nunca sobre un `pending` en
 * curso — alguien podría estar pagando en ese instante), desde
 * RegistrationService::updatePaymentStatus(), después de
 * notificarReversionCupo() (el email todavía necesita el correo del
 * participante).
 *
 * `Persona` es una cuenta GLOBAL (Authenticatable con su propio
 * login/token, matcheada por numero_documento/email, sin FK a evento ni
 * a registration — ver Persona.php) compartida por TODAS las
 * inscripciones que esa persona hizo en cualquier evento. Por eso, antes
 * de borrarla, se chequea que no tenga ninguna OTRA inscripción
 * paid/pending vigente en NINGÚN evento — si la tiene, se borra el
 * Participante de esta inscripción cancelada, pero Persona sobrevive
 * (borrarla rompería su login para siempre, en cualquier otro evento).
 *
 * No retroactivo — solo aplica hacia adelante desde que se activa el
 * flag, nunca sobre datos históricos ya pending/cancelled (decisión
 * explícita del usuario).
 *
 * Pagos tardíos (27/12/2026) — ver PLAN-PAGOS-TARDIOS-19122026.md §1. Dos
 * cambios: (1) antes de borrar se guarda una copia de los participantes en
 * `registrations.participantes_respaldo` (RespaldoParticipantes), en la
 * misma transacción — si la copia falla, no se borra nada; así un pago que
 * llega tarde puede restaurar al corredor. (2) La cuenta `Persona` ya no se
 * borra acá: la borra a los 7 días PurgarPersonasCanceladasAction (comando
 * diario personas:purgar-canceladas), con la misma regla de abajo.
 */
class PurgarDatosPersonaCanceladaAction
{
    public function __construct(private readonly RespaldoParticipantes $respaldo)
    {
    }

    public function handle(Registration $registration): void
    {
        $evento = Evento::find($registration->evento_id);
        // Default seguro: si el evento no existe (no debería pasar) o
        // mantiene datos (default true), no se toca nada.
        if (!$evento || $evento->mantener_datos_persona) {
            return;
        }

        // Seguridad: un participante con un resultado real cargado (ej.
        // sincronizado desde ChronoTrack) no se toca — sería borrar un dato
        // de carrera legítimo, no solo datos de una inscripción que nunca se
        // completó.
        $aBorrar = $registration->participants()->with('resultado')->get()
            ->filter(fn (Participante $participante) => !$participante->resultado)
            ->values();

        if ($aBorrar->isEmpty()) {
            return;
        }

        DB::transaction(function () use ($registration, $aBorrar) {
            $this->respaldo->guardar($registration, $aBorrar->pluck('id')->map(fn ($id) => (int) $id)->all());

            // Las tablas hijas tienen cascadeOnDelete() a nivel de BD — borrar
            // el participante alcanza (ya quedaron en la copia).
            Participante::whereKey($aBorrar->pluck('id'))->delete();
        });

        Log::info('purgar-datos-persona-cancelada', [
            'referencia' => $registration->referencia,
            'evento_id'  => $registration->evento_id,
            'participantes_purgados' => $aBorrar->count(),
            'con_copia' => true,
        ]);
    }
}
