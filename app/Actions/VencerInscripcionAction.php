<?php

namespace App\Actions;

use App\Models\Registration;
use App\Services\EstadoPasarelaService;
use App\Services\RegistrationService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;

/**
 * Pagos tardíos (27/12/2026) — PLAN-PAGOS-TARDIOS-19122026.md §3.
 *
 * Antes de cancelar una inscripción pendiente vencida le pregunta a la
 * pasarela si se pagó (EstadoPasarelaService). Lo usan
 * ExpirarInscripcionesPendientesAction y notificaciones:revertir-cupo.
 *
 * - pagado: la confirma por el camino normal (comprobante incluido).
 * - pendiente o no_aplica: la cancela, como siempre.
 * - desconocido: no la cancela y lo vuelve a intentar en la próxima corrida;
 *   pasadas 24 h desde el vencimiento la cancela igual y lo deja en el log.
 */
class VencerInscripcionAction
{
    public const CANCELADA = 'cancelada';
    public const CONFIRMADA = 'confirmada';
    public const ESPERANDO = 'esperando';

    public const HORAS_ESPERA = 24;

    public function __construct(
        private readonly RegistrationService $registrationService,
        private readonly EstadoPasarelaService $pasarela,
    ) {
    }

    public function handle(Registration $registration, Carbon $vence): string
    {
        $estado = $this->pasarela->consultar($registration);

        if ($estado === EstadoPasarelaService::PAGADO) {
            Log::channel('pagos')->info('Inscripción vencida que sí estaba pagada: se confirma', [
                'referencia' => $registration->referencia,
                'tipo_pago' => $registration->tipo_pago,
            ]);
            $this->registrationService->updatePaymentStatus($registration->referencia, 'paid');

            return self::CONFIRMADA;
        }

        if ($estado === EstadoPasarelaService::DESCONOCIDO) {
            if (now()->lessThan($vence->copy()->addHours(self::HORAS_ESPERA))) {
                return self::ESPERANDO;
            }

            Log::channel('pagos')->warning('Se cancela sin saber si se pagó: la pasarela no respondió en 24 h', [
                'referencia' => $registration->referencia,
                'tipo_pago' => $registration->tipo_pago,
            ]);
        }

        $this->registrationService->updatePaymentStatus($registration->referencia, 'cancelled');

        return self::CANCELADA;
    }
}
