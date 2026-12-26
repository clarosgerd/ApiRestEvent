<?php

namespace App\Actions;

use App\Models\Participante;
use App\Models\Persona;
use App\Models\Registration;
use App\Support\RespaldoParticipantes;
use Illuminate\Support\Facades\Log;

/**
 * Pagos tardíos (27/12/2026) — ver PLAN-PAGOS-TARDIOS-19122026.md §1.
 *
 * Borra las cuentas `Persona` de las inscripciones canceladas hace 7 días o
 * más cuyos participantes ya se purgaron (PurgarDatosPersonaCanceladaAction
 * dejó la copia). Antes se borraban en el momento de cancelar; con 7 días
 * de margen, un pago que llega tarde encuentra la cuenta todavía.
 *
 * Misma regla que antes: la cuenta sobrevive si esa persona tiene otra
 * inscripción vigente (en cualquier evento). Además no toca cuentas creadas
 * después de la cancelación (la persona volvió a registrarse).
 */
class PurgarPersonasCanceladasAction
{
    public const DIAS = 7;

    public function __construct(private readonly RespaldoParticipantes $respaldo)
    {
    }

    /**
     * @return array{inscripciones: int, personas: int}
     */
    public function handle(): array
    {
        $inscripciones = 0;
        $personas = 0;

        Registration::where('pago_status', 'cancelled')
            ->whereNotNull('participantes_respaldo')
            ->whereNull('personas_purgadas_at')
            ->where('participantes_respaldo_at', '<=', now()->subDays(self::DIAS))
            ->with('evento')
            ->chunkById(100, function ($registrations) use (&$inscripciones, &$personas) {
                foreach ($registrations as $registration) {
                    // Si el organizador volvió a pedir que se guarden los datos,
                    // las cuentas se dejan.
                    if (!$registration->evento || !$registration->evento->mantener_datos_persona) {
                        $personas += $this->purgar($registration);
                    }

                    $registration->forceFill(['personas_purgadas_at' => now()])->save();
                    $inscripciones++;
                }
            });

        return ['inscripciones' => $inscripciones, 'personas' => $personas];
    }

    private function purgar(Registration $registration): int
    {
        $borradas = 0;

        foreach ($this->respaldo->identidades($registration) as $id) {
            if (empty($id['documento']) && empty($id['correo'])) {
                continue;
            }

            // Vigente = tiene otra inscripción (en cualquier evento, no solo
            // este) que no sea cancelled/failed — mismo criterio que
            // FormType::inscritosVigentes().
            $tieneOtraValida = Participante::where(function ($q) use ($id) {
                    $q->where('numero_documento', $id['documento'])
                        ->orWhere('correo', $id['correo']);
                })
                ->whereHas('registration', fn ($q) => $q->whereNotIn('pago_status', ['cancelled', 'failed']))
                ->exists();

            if ($tieneOtraValida) {
                continue;
            }

            $persona = Persona::where(function ($q) use ($id) {
                    $q->where('numero_documento', $id['documento'])
                        ->orWhere('email', $id['correo']);
                })
                ->where('created_at', '<=', $registration->participantes_respaldo_at)
                ->first();

            if ($persona) {
                $persona->delete();
                $borradas++;
            }
        }

        if ($borradas > 0) {
            Log::info('purgar-personas-canceladas', [
                'referencia' => $registration->referencia,
                'evento_id' => $registration->evento_id,
                'personas_borradas' => $borradas,
            ]);
        }

        return $borradas;
    }
}
