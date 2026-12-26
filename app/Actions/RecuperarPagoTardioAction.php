<?php

namespace App\Actions;

use App\Mail\PagoTardioMail;
use App\Models\PagoTardio;
use App\Models\Participante;
use App\Models\Registration;
use App\Support\RespaldoParticipantes;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;

/**
 * Pagos tardíos (27/12/2026) — ver PLAN-PAGOS-TARDIOS-19122026.md §2.
 *
 * Un pago llegó para una inscripción que ya estaba cancelada (la venció
 * ExpirarInscripcionesPendientesAction), o una inscripción quedó `paid` sin
 * participante (un UPDATE externo la marcó pagada después de purgarla; caso
 * Navirun 2026). Decide si se puede recuperar y deja el corredor de vuelta:
 *
 * | Situación                                         | Resultado        |
 * |---------------------------------------------------|------------------|
 * | Anulada en Caja                                   | nunca se revive  |
 * | El corredor ya tiene otra inscripción vigente     | no se duplica    |
 * | Tiene participante, o copia que se restaura       | recuperado       |
 * | No tiene copia (cancelada antes de este cambio)   | sin cambios      |
 * | La copia no se pudo restaurar                     | sin cambios      |
 *
 * No cambia `pago_status`: quien llama decide (el webhook sigue el camino
 * normal de RegistrationService a `paid`; el barrido ya la encuentra paid).
 * Un pago tardío se acepta aunque el cupo esté lleno; se indica en el aviso.
 *
 * Avisa una sola vez por caso (o de nuevo si se recupera después) al
 * organizador y a `PAGOS_AVISO_CORREO`, sin datos personales del corredor.
 */
class RecuperarPagoTardioAction
{
    public function __construct(private readonly RespaldoParticipantes $respaldo)
    {
    }

    public function handle(Registration $registration, string $origen): ?PagoTardio
    {
        if ($registration->origen_legado) {
            return null;
        }

        $caso = DB::transaction(function () use ($registration, $origen) {
            // Serializa dos llegadas del mismo pago (webhook + polling + barrido).
            $registration = Registration::whereKey($registration->id)->lockForUpdate()->firstOrFail();
            $caso = PagoTardio::firstOrNew(['registration_id' => $registration->id]);

            // Ya recuperada y vigente: otra llegada del mismo pago, nada que hacer.
            if ($caso->exists && $caso->resultado === PagoTardio::RECUPERADO
                && !in_array($registration->pago_status, ['cancelled', 'failed'], true)) {
                return $caso;
            }

            $anterior = $caso->exists ? $caso->resultado : null;
            [$resultado, $detalle, $sobreCupo] = $this->decidir($registration);

            $caso->fill([
                'orden' => $registration->pay_order_number,
                'origen' => $caso->exists ? $caso->origen : $origen,
                'resultado' => $resultado,
                'detalle' => $detalle,
                'sobre_cupo' => $sobreCupo,
                'resuelto_at' => $resultado === PagoTardio::RECUPERADO ? now() : null,
            ]);

            // Se avisa la primera vez y cuando cambia el resultado (p. ej. se
            // arregló lo que faltaba y ahora sí se recuperó).
            if ($anterior !== $resultado) {
                $caso->avisado_at = null;
            }

            $caso->save();

            return $caso;
        });

        Log::warning('pago-tardio', [
            'referencia' => $registration->referencia,
            'origen' => $origen,
            'resultado' => $caso->resultado,
            'detalle' => $caso->detalle,
        ]);

        if ($caso->avisado_at === null) {
            $this->avisar($caso);
        }

        return $caso;
    }

    /**
     * @return array{0: string, 1: string|null, 2: bool}
     */
    private function decidir(Registration $registration): array
    {
        $anulada = DB::table('caja_movimientos')
            ->where('registration_id', $registration->id)
            ->where('tipo', 'anulacion')
            ->exists();

        if ($anulada) {
            return [PagoTardio::ANULADA, 'La inscripción fue anulada en Caja: no se revive. Si el pago entró, hay que devolverlo.', false];
        }

        $tieneParticipantes = $registration->participants()->exists();
        $documentos = $tieneParticipantes
            ? $registration->participants()->pluck('numero_documento')->filter()->all()
            : array_values(array_filter(array_column($this->respaldo->identidades($registration), 'documento')));

        $otra = $documentos === [] ? null : Registration::where('evento_id', $registration->evento_id)
            ->whereKeyNot($registration->id)
            ->whereNotIn('pago_status', ['cancelled', 'failed'])
            ->whereHas('participants', fn ($q) => $q->whereIn('numero_documento', $documentos))
            ->value('referencia');

        if ($otra) {
            return [PagoTardio::DUPLICADO, "El corredor ya tiene otra inscripción vigente en el evento ({$otra}): pagó dos veces. No se duplica; hay que devolver uno de los pagos.", false];
        }

        if (!$tieneParticipantes) {
            if (!$this->respaldo->tieneCopia($registration)) {
                return [PagoTardio::SIN_COPIA, 'La inscripción no tiene participante ni copia (se canceló antes de que existiera la copia). Hay que cargar al corredor a mano o devolver el pago.', false];
            }

            $restaurado = $this->respaldo->restaurar($registration);
            if ($restaurado['motivo'] !== null) {
                return [PagoTardio::ERROR_RESTAURAR, $restaurado['motivo'], false];
            }
        }

        $sobreCupo = $this->sobreCupo($registration);

        return [
            PagoTardio::RECUPERADO,
            $sobreCupo ? 'Se recuperó con el corredor. El tipo de inscripción ya tenía el cupo lleno: queda un inscrito por encima del cupo.' : 'Se recuperó con el corredor.',
            $sobreCupo,
        ];
    }

    private function sobreCupo(Registration $registration): bool
    {
        $formType = $registration->formType;
        if (!$formType || (int) $formType->cupo_total <= 0) {
            return false;
        }

        $propios = Participante::where('registration_id', $registration->id)->count();
        $vigentes = $formType->inscritosVigentes();
        // Si ya está paid (barrido), ya se cuenta entre los vigentes.
        $total = in_array($registration->pago_status, ['cancelled', 'failed'], true) ? $vigentes + $propios : $vigentes;

        return $total > (int) $formType->cupo_total;
    }

    private function avisar(PagoTardio $caso): void
    {
        $registration = $caso->registration()->with('evento.organizador')->first();
        $destinatarios = array_values(array_unique(array_filter([
            $registration?->evento?->organizador?->email,
            config('services.pagos.aviso_correo'),
        ])));

        if ($destinatarios === []) {
            return;
        }

        try {
            foreach ($destinatarios as $correo) {
                Mail::to($correo)->send(new PagoTardioMail($caso));
            }
            $caso->forceFill(['avisado_at' => now()])->save();
        } catch (\Throwable $e) {
            Log::error("No se pudo avisar el pago tardío de {$registration?->referencia}: {$e->getMessage()}");
        }
    }
}
