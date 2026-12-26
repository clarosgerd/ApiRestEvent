<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Pagos tardíos (27/12/2026) — ver
 * brain/api_rest_event/PLAN-PAGOS-TARDIOS-19122026.md §1.
 *
 * Al cancelar una inscripción de un evento con `mantener_datos_persona=0`,
 * PurgarDatosPersonaCanceladaAction borraba al participante. Si el pago
 * llegaba después (caso Navirun 2026), la inscripción quedaba `paid` sin
 * corredor. Ahora, antes de borrar, se guarda una copia de las filas del
 * participante y de sus tablas hijas en `participantes_respaldo`, para
 * poder restaurarlo. La copia no se borra nunca (decisión del usuario);
 * solo se vacía al restaurarla, porque los datos vuelven a su tabla.
 *
 * `personas_purgadas_at`: la cuenta `Persona` ya no se borra al cancelar
 * sino a los 7 días (comando personas:purgar-canceladas); esto marca que ya
 * se procesó.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('registrations', function (Blueprint $table) {
            $table->json('participantes_respaldo')->nullable()->after('origen_sync_externo');
            $table->timestamp('participantes_respaldo_at')->nullable()->after('participantes_respaldo');
            $table->timestamp('personas_purgadas_at')->nullable()->after('participantes_respaldo_at');
        });
    }

    public function down(): void
    {
        Schema::table('registrations', function (Blueprint $table) {
            $table->dropColumn(['participantes_respaldo', 'participantes_respaldo_at', 'personas_purgadas_at']);
        });
    }
};
