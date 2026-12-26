<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Pagos tardíos (27/12/2026) — ver
 * brain/api_rest_event/PLAN-PAGOS-TARDIOS-19122026.md §2.
 *
 * Un caso por inscripción cuyo pago llegó cuando ya estaba cancelada, o que
 * quedó `paid` sin participante. Guarda qué se hizo (resultado) y cuándo se
 * avisó al organizador y al equipo, para no avisar dos veces.
 *
 * resultado: recuperado | sin_copia | duplicado | anulada | error_restaurar
 * origen: webhook (llegó el pago por la app) | barrido (comando cada 5 min) |
 *         conciliacion (se le preguntó a la pasarela)
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('pagos_tardios', function (Blueprint $table) {
            $table->id();
            $table->foreignId('registration_id')->unique()->constrained('registrations')->cascadeOnDelete();
            $table->string('orden', 255)->nullable();
            $table->string('origen', 20);
            $table->string('resultado', 30);
            $table->text('detalle')->nullable();
            $table->boolean('sobre_cupo')->default(false);
            $table->timestamp('avisado_at')->nullable();
            $table->timestamp('resuelto_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('pagos_tardios');
    }
};
