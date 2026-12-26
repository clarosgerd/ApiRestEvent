<?php

namespace App\Console\Commands;

use App\Actions\PurgarPersonasCanceladasAction;
use Illuminate\Console\Command;

/**
 * Pagos tardíos (27/12/2026) — ver PurgarPersonasCanceladasAction y
 * PLAN-PAGOS-TARDIOS-19122026.md §1.
 */
class PurgarPersonasCanceladas extends Command
{
    protected $signature = 'personas:purgar-canceladas';

    protected $description = 'Borra las cuentas Persona de inscripciones canceladas hace 7 días o más (eventos sin mantener datos), salvo que tengan otra inscripción vigente.';

    public function handle(PurgarPersonasCanceladasAction $action): int
    {
        $resultado = $action->handle();

        $this->info("Inscripciones procesadas: {$resultado['inscripciones']} · cuentas Persona borradas: {$resultado['personas']}");

        return self::SUCCESS;
    }
}
