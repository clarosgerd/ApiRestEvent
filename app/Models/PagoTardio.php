<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Pagos tardíos (27/12/2026) — un caso por inscripción. Ver
 * RecuperarPagoTardioAction y PLAN-PAGOS-TARDIOS-19122026.md §2.
 */
class PagoTardio extends Model
{
    public const RECUPERADO = 'recuperado';
    public const SIN_COPIA = 'sin_copia';
    public const DUPLICADO = 'duplicado';
    public const ANULADA = 'anulada';
    public const ERROR_RESTAURAR = 'error_restaurar';

    protected $table = 'pagos_tardios';

    protected $fillable = [
        'registration_id',
        'orden',
        'origen',
        'resultado',
        'detalle',
        'sobre_cupo',
        'avisado_at',
        'resuelto_at',
    ];

    protected $casts = [
        'sobre_cupo' => 'boolean',
        'avisado_at' => 'datetime',
        'resuelto_at' => 'datetime',
    ];

    public function registration(): BelongsTo
    {
        return $this->belongsTo(Registration::class);
    }
}
