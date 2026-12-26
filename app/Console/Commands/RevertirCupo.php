<?php

namespace App\Console\Commands;

use App\Actions\VencerInscripcionAction;
use App\Models\RegistrationNotification;
use Illuminate\Console\Command;

class RevertirCupo extends Command
{
    protected $signature = 'notificaciones:revertir-cupo';

    protected $description = 'Cancela inscripciones pendientes cuyos días de gracia (tras el 2do aviso de 15 días) ya vencieron.';

    public function handle(VencerInscripcionAction $vencer): int
    {
        $revertidos = 0;

        RegistrationNotification::where('tipo', 'recordatorio_15')
            ->where('canal', 'email')
            ->with('registration.evento.organizador')
            ->chunkById(100, function ($notificaciones) use ($vencer, &$revertidos) {
                foreach ($notificaciones as $notificacion) {
                    $registration = $notificacion->registration;

                    // Ya pagó, ya se revirtió, o falló por otra razón — nada que hacer.
                    if (!$registration || $registration->pago_status !== 'pending') {
                        continue;
                    }

                    // (int) explícito (19/08/2026) — mismo motivo que
                    // ExpirarInscripcionesPendientesAction: aunque
                    // Organizador::$casts ya tiene 'dias_gracia_reversion'
                    // => 'integer', esto es defensa en profundidad barata
                    // para el mismo TypeError de Carbon si ese cast se
                    // llegara a perder.
                    $diasGracia = (int) ($registration->evento?->organizador?->dias_gracia_reversion ?? 3);
                    $vence      = $notificacion->enviado_at->copy()->addDays($diasGracia);

                    if (now()->greaterThanOrEqualTo($vence)) {
                        // Pagos tardíos (27/12/2026): antes pregunta a la
                        // pasarela si se pagó — ver VencerInscripcionAction.
                        if ($vencer->handle($registration, $vence) === VencerInscripcionAction::CANCELADA) {
                            $revertidos++;
                        }
                    }
                }
            });

        $this->info("Registros revertidos: {$revertidos}");

        return self::SUCCESS;
    }
}
