<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * Rutas que confirman pagos (26/12/2026) — ver
 * brain/api_rest_event/PLAN-PAGOS-TARDIOS-19122026.md §4.
 *
 * `PATCH /registrations/{ref}/payment`, `/pagos-saldo/{ref}/confirmar` y
 * `/pagos-adicionales/{ref}/confirmar` marcaban un pago como pagado a
 * cualquiera que conociera la referencia. Las llama el backend de
 * elascenso/event (server-to-server), que ahora manda el mismo secreto que
 * ya usa para `/internal/*` (`X-Internal-Secret` = `INTERNAL_API_SECRET`).
 *
 * Se enciende en dos pasos con `PAGOS_EXIGIR_SECRETO`:
 * - `false` (inicial): deja pasar, pero registra en el canal `pagos` la IP,
 *   la ruta y el user agent de cada llamada sin secreto válido, para ver
 *   quién más las usa (p. ej. elascenso-blade) antes de cortar.
 * - `true`: responde 403 a quien no mande el secreto.
 *
 * Con el secreto vacío en el .env y el interruptor en `true`, rechaza todo
 * (fail-closed), igual que RequiresInternalSecret.
 */
class RequiresPaymentSecret
{
    public function handle(Request $request, Closure $next)
    {
        $expected = (string) config('services.internal.secret', '');
        $provided = (string) $request->header('X-Internal-Secret', '');

        if ($expected !== '' && $provided !== '' && hash_equals($expected, $provided)) {
            return $next($request);
        }

        $exigir = (bool) config('services.pagos.exigir_secreto', false);

        Log::channel('pagos')->warning('Confirmación de pago sin secreto válido', [
            'ruta'       => $request->method() . ' ' . $request->path(),
            'ip'         => $request->ip(),
            'user_agent' => mb_substr((string) $request->userAgent(), 0, 200),
            'motivo'     => $provided === '' ? 'sin secreto' : 'secreto incorrecto',
            'rechazada'  => $exigir,
        ]);

        if ($exigir) {
            throw new HttpException(403, 'No autorizado.');
        }

        return $next($request);
    }
}
