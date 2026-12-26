<?php

namespace App\Services;

use App\Models\Registration;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Pagos tardíos (27/12/2026) — PLAN-PAGOS-TARDIOS-19122026.md §3.
 *
 * Le pregunta a la pasarela, a través de `event`
 * (api/interno_estado_pago.php), si una inscripción se pagó. ApiRestEvent no
 * tiene las credenciales de SIP ni de Multipago: las tiene `event`.
 *
 * Responde una de las constantes. Con `EVENT_INTERNAL_URL` vacío, o para
 * tipos de pago que no son de pasarela, responde NO_APLICA y quien llama
 * sigue como antes de este cambio.
 */
class EstadoPasarelaService
{
    public const PAGADO = 'pagado';
    public const PENDIENTE = 'pendiente';
    public const DESCONOCIDO = 'desconocido';
    public const NO_APLICA = 'no_aplica';

    private const TIPOS = ['sip', 'multipago'];

    /** Tras estos fallos seguidos de `event` deja de preguntar en esta corrida. */
    private const MAX_FALLOS_SEGUIDOS = 3;

    private int $fallosSeguidos = 0;

    public function consultar(Registration $registration): string
    {
        $url = (string) config('services.event_internal.url', '');
        $tipo = strtolower((string) $registration->tipo_pago);

        if ($url === '' || !in_array($tipo, self::TIPOS, true)) {
            return self::NO_APLICA;
        }

        if ($this->fallosSeguidos >= self::MAX_FALLOS_SEGUIDOS) {
            return self::DESCONOCIDO;
        }

        try {
            $respuesta = Http::timeout(5)
                ->acceptJson()
                ->withHeaders(['X-Internal-Secret' => (string) config('services.internal.secret', '')])
                ->get($url, [
                    'referencia' => $registration->referencia,
                    'tipo_pago' => $tipo,
                    'evento_id' => $registration->evento_id,
                    'pay_order_number' => $registration->pay_order_number,
                ]);
        } catch (\Throwable $e) {
            $this->fallosSeguidos++;
            $this->log($registration, 'sin_respuesta', $e->getMessage());

            return self::DESCONOCIDO;
        }

        $estado = $respuesta->successful() ? $respuesta->json('estado') : null;
        if (!in_array($estado, [self::PAGADO, self::PENDIENTE, self::DESCONOCIDO, self::NO_APLICA], true)) {
            $this->fallosSeguidos++;
            $this->log($registration, 'respuesta_invalida', "HTTP {$respuesta->status()}");

            return self::DESCONOCIDO;
        }

        $this->fallosSeguidos = 0;

        if ($estado === self::DESCONOCIDO) {
            $this->log($registration, 'pasarela_no_responde', (string) $respuesta->json('motivo'));
        }

        return $estado;
    }

    private function log(Registration $registration, string $motivo, string $detalle): void
    {
        Log::channel('pagos')->warning('No se pudo saber si la inscripción se pagó', [
            'referencia' => $registration->referencia,
            'tipo_pago' => $registration->tipo_pago,
            'motivo' => $motivo,
            'detalle' => mb_substr($detalle, 0, 200),
        ]);
    }
}
