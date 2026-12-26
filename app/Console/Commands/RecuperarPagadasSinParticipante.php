<?php

namespace App\Console\Commands;

use App\Actions\RecuperarPagoTardioAction;
use App\Models\PagoTardio;
use App\Models\Registration;
use App\Services\NotificacionService;
use Illuminate\Console\Command;

/**
 * Pagos tardíos (27/12/2026) — PLAN-PAGOS-TARDIOS-19122026.md §2.
 *
 * Caso Navirun 2026: la inscripción venció, se borró el participante y
 * horas después un proceso externo la marcó `paid` con un UPDATE directo en
 * la base, sin pasar por la app. Este barrido, cada 5 minutos, busca las
 * `paid` sin participante y les devuelve el corredor desde la copia
 * (RecuperarPagoTardioAction). Así se cubre ese UPDATE sin tener que
 * encontrarlo.
 *
 * Una vez avisado un caso que no se pudo recuperar (sin copia, pago doble,
 * anulada en Caja), no se vuelve a revisar en cada corrida: con
 * `--reintentar` se revisan de nuevo (p. ej. después de cargar a mano lo que
 * faltaba para restaurar).
 */
class RecuperarPagadasSinParticipante extends Command
{
    protected $signature = 'pagos:recuperar-sin-participante
        {--dias=30 : Ventana de inscripciones a revisar, por fecha de creación}
        {--reintentar : Revisar también los casos ya avisados que no se recuperaron}
        {--dry-run : Solo listar}';

    protected $description = 'Devuelve el corredor a las inscripciones pagadas que quedaron sin participante (pago tardío marcado desde afuera de la app).';

    public function handle(RecuperarPagoTardioAction $recuperar, NotificacionService $notificaciones): int
    {
        $query = Registration::where('pago_status', 'paid')
            ->whereNull('origen_legado')
            ->where('created_at', '>=', now()->subDays((int) $this->option('dias')))
            ->whereDoesntHave('participants');

        if (!$this->option('reintentar')) {
            $query->whereNotExists(fn ($q) => $q->selectRaw('1')
                ->from('pagos_tardios')
                ->whereColumn('pagos_tardios.registration_id', 'registrations.id'));
        }

        if ($this->option('dry-run')) {
            $referencias = $query->pluck('referencia');
            $this->info("[dry-run] {$referencias->count()} inscripción(es) pagada(s) sin participante:");
            foreach ($referencias as $referencia) {
                $this->line(" - {$referencia}");
            }

            return self::SUCCESS;
        }

        $resultados = [];
        $query->chunkById(100, function ($registrations) use ($recuperar, $notificaciones, &$resultados) {
            foreach ($registrations as $registration) {
                $caso = $recuperar->handle($registration, 'barrido');
                if (!$caso) {
                    continue;
                }
                $resultados[$caso->resultado] = ($resultados[$caso->resultado] ?? 0) + 1;

                // El UPDATE externo no pasó por updatePaymentStatus(): el
                // comprobante sale acá (idempotente, nunca se duplica).
                if ($caso->resultado === PagoTardio::RECUPERADO) {
                    $notificaciones->notificarPagoConfirmado($registration->fresh());
                }
            }
        });

        $this->info($resultados === []
            ? 'Sin inscripciones pagadas sin participante.'
            : collect($resultados)->map(fn ($n, $r) => "{$r}: {$n}")->implode(', '));

        return self::SUCCESS;
    }
}
