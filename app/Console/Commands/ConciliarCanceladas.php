<?php

namespace App\Console\Commands;

use App\Actions\RecuperarPagoTardioAction;
use App\Models\PagoTardio;
use App\Models\Registration;
use App\Services\EstadoPasarelaService;
use App\Services\RegistrationService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;

/**
 * Pagos tardíos (27/12/2026) — PLAN-PAGOS-TARDIOS-19122026.md §2 y §3.
 *
 * Cada hora le pregunta a la pasarela (SIP y Multipago, a través de `event`)
 * por las inscripciones canceladas de los últimos 7 días. Si alguna se pagó
 * y el aviso de la pasarela nunca llegó, se recupera con
 * RecuperarPagoTardioAction, igual que si hubiera llegado el webhook.
 *
 * Cada inscripción se pregunta como mucho cada 6 horas, y con tope de
 * consultas por corrida, para no cargar a la pasarela. Sin
 * EVENT_INTERNAL_URL no hace nada.
 */
class ConciliarCanceladas extends Command
{
    protected $signature = 'pagos:conciliar-canceladas
        {--limite=50 : Máximo de consultas a la pasarela por corrida}
        {--dias=7 : Canceladas en los últimos N días}';

    protected $description = 'Pregunta a la pasarela por las inscripciones canceladas recientes y recupera las que sí se pagaron.';

    private const HORAS_ENTRE_CONSULTAS = 6;

    public function handle(
        EstadoPasarelaService $pasarela,
        RecuperarPagoTardioAction $recuperar,
        RegistrationService $registrationService,
    ): int {
        if ((string) config('services.event_internal.url', '') === '') {
            $this->info('EVENT_INTERNAL_URL vacío: no se concilia.');

            return self::SUCCESS;
        }

        $limite = max(1, (int) $this->option('limite'));
        $desde = now()->subDays((int) $this->option('dias'));
        $consultas = 0;
        $recuperadas = 0;

        $candidatas = Registration::where('pago_status', 'cancelled')
            ->whereNull('origen_legado')
            ->whereRaw('LOWER(tipo_pago) IN (?, ?)', ['sip', 'multipago'])
            ->whereRaw('COALESCE(participantes_respaldo_at, updated_at) >= ?', [$desde])
            ->whereNotExists(fn ($q) => $q->selectRaw('1')
                ->from('pagos_tardios')
                ->whereColumn('pagos_tardios.registration_id', 'registrations.id'))
            ->orderByDesc('id')
            ->cursor();

        foreach ($candidatas as $registration) {
            if ($consultas >= $limite) {
                break;
            }
            if (strtolower((string) $registration->tipo_pago) === 'multipago' && empty($registration->pay_order_number)) {
                continue; // sin orden no hay nada que se haya podido pagar
            }

            $clave = "pagos:conciliada:{$registration->id}";
            if (Cache::has($clave)) {
                continue;
            }

            $consultas++;
            $estado = $pasarela->consultar($registration);

            if ($estado === EstadoPasarelaService::DESCONOCIDO) {
                continue; // se vuelve a preguntar en la próxima corrida
            }
            Cache::put($clave, true, now()->addHours(self::HORAS_ENTRE_CONSULTAS));

            if ($estado !== EstadoPasarelaService::PAGADO) {
                continue;
            }

            $caso = $recuperar->handle($registration, 'conciliacion');
            if ($caso?->resultado === PagoTardio::RECUPERADO) {
                $registrationService->updatePaymentStatus($registration->referencia, 'paid');
                $recuperadas++;
            }
        }

        $this->info("Consultas a la pasarela: {$consultas}. Recuperadas: {$recuperadas}.");

        return self::SUCCESS;
    }
}
