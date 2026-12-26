<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Notifications\Notifiable;


class Registration extends Model
{
    /** @use HasFactory<\Database\Factories\RegistrationFactory> */
    use HasFactory,Notifiable;
     protected $fillable = [
        'referencia',
        'fecha',
        'evento_id',
        'form_types_id',
        'evento_nombre',
        'tipo_pago',
        'pago_status',
        // Reserva de cupo con seña (21/10/2026) — ver migraciones
        // add_saldo_pendiente_to_registrations_table y
        // add_reserva_tracking_to_registrations_table.
        'saldo_pendiente',
        'monto_reserva_cobrado',
        'reserva_pagada_at',
        'pay_order_number',
        // Inscripción en BOB y USD (18/08/2026) — ver
        // brain/PLAN-INSCRIPCION-BOB-USD-IMPLEMENTACION.md. Snapshot de la
        // moneda y la tasa al confirmar el pago (USD) o null/BOB en el
        // camino legacy. Default 'BOB' en la BD.
        'moneda_pago',
        'tipo_cambio_aplicado',
        'total_pagado',
        'origen_legado', // ETL de datos históricos 2014-hoy, ver elascenso/event/brain/
        'origen_sync_externo', // Sync pull con id externo estable (23/09/2026), ver SincronizarParticipanteExternoAction
    ];

    protected $casts = [
        'fecha' => 'datetime',
        'moneda_pago' => 'string',
        'tipo_cambio_aplicado' => 'decimal:4',
        'total_pagado' => 'decimal:2',
        'saldo_pendiente' => 'decimal:2',
        'monto_reserva_cobrado' => 'decimal:2',
        'reserva_pagada_at' => 'datetime',
        // Pagos tardíos (27/12/2026), ver RespaldoParticipantes.
        'participantes_respaldo' => 'array',
        'participantes_respaldo_at' => 'datetime',
        'personas_purgadas_at' => 'datetime',
    ];

    /**
     * La copia de los participantes borrados (datos personales) nunca sale
     * en una respuesta de la API. Ver RespaldoParticipantes.
     */
    protected $hidden = ['participantes_respaldo'];

    public function totals(): HasOne
    {
        return $this->hasOne(RegistrationTotal::class);
    }

    /**
     * SmartStand (29/09/2026) — relación inversa de
     * `EmpresaExpositora::registration()`, agregada para poder detectar con
     * `whereDoesntHave` una inscripción de expositor pagada cuya cuenta
     * nunca se creó (ver ReenviarCredencialesExpositorFaltantes).
     */
    public function empresaExpositora(): HasOne
    {
        return $this->hasOne(EmpresaExpositora::class);
    }

    public function participants(): HasMany
    {
        return $this->hasMany(Participante::class);
    }

    public function formType(): BelongsTo
    {
        return $this->belongsTo(FormType::class, 'form_types_id');
    }

    public function evento(): BelongsTo
    {
        return $this->belongsTo(Evento::class, 'evento_id');
    }

    public function auditLogs(): HasMany
    {
        return $this->hasMany(AuditLog::class);
    }

    // Diagnóstico correo de pago confirmado faltante (04/09/2026) — ver
    // App\Console\Commands\ReenviarPagoConfirmadoFaltante. No existía
    // ninguna relación inversa hacia registration_notifications todavía.
    // Nombrada distinto de `notifications()` a propósito: ese nombre ya
    // lo define el trait `Notifiable` (usado arriba) para el sistema de
    // notificaciones nativo de Laravel — sobrescribirlo sería una colisión
    // silenciosa con algo no relacionado a `registration_notifications`.
    public function registrationNotifications(): HasMany
    {
        return $this->hasMany(RegistrationNotification::class);
    }

    // Reporte de trazabilidad cross-evento (10/09/2026) — no existía
    // ninguna relación inversa hacia pagos_adicionales_inscripcion todavía
    // (solo PagoAdicionalInscripcion::registration() belongsTo). Ver
    // ReporteTrazabilidadData::paginar().
    public function pagosAdicionales(): HasMany
    {
        return $this->hasMany(PagoAdicionalInscripcion::class);
    }

    // Reporte "Detalle de inscritos" (11/10/2026) — columna de observaciones
    // de caja a pedido del usuario. No existía ninguna relación inversa
    // hacia caja_movimientos todavía (solo CajaMovimiento::registration()
    // belongsTo). Ver ParticipanteExportData::mapear().
    public function cajaMovimientos(): HasMany
    {
        return $this->hasMany(CajaMovimiento::class);
    }
}
