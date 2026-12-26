<?php

namespace App\Mail;

use App\Models\PagoTardio;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Queue\SerializesModels;

/**
 * Pagos tardíos (27/12/2026) — aviso al organizador y al equipo de un pago
 * que llegó con la inscripción ya cancelada o sin participante. Lleva la
 * referencia, la orden, el monto y qué hacer; nunca CI, dirección ni otros
 * datos personales del corredor. Ver RecuperarPagoTardioAction.
 */
class PagoTardioMail extends Mailable
{
    use Queueable, SerializesModels;

    public function __construct(public PagoTardio $caso)
    {
    }

    public function build(): self
    {
        $registration = $this->caso->registration()->with('totals')->first();
        $recuperado = $this->caso->resultado === PagoTardio::RECUPERADO;

        return $this->subject(($recuperado ? 'Pago tardío recuperado' : 'Pago tardío para revisar') . " — {$registration?->evento_nombre} [{$registration?->referencia}]")
            ->view('emails.pago-tardio')
            ->with([
                'caso' => $this->caso,
                'registration' => $registration,
                'recuperado' => $recuperado,
                'monto' => $registration?->totals?->grand_total,
            ]);
    }
}
