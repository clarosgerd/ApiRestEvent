<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Todas las tareas programadas escriben su salida acá (append, no overwrite)
// — sin esto, un `$this->info(...)` de un comando corrido por cron no queda
// en ningún lado (no es lo mismo que storage/logs/laravel.log, que solo
// recibe excepciones no atrapadas vía el manejador de errores de Laravel).
// Sirve para diferenciar "corrió y no había nada que hacer" de "nunca corrió".
$schedulerLog = storage_path('logs/scheduler.log');

// ── Operaciones del sistema (ver brain/PLAN-NOTIFICACIONES.md §4) ───────
Schedule::command('eventos:cerrar-finalizados')->daily()->appendOutputTo($schedulerLog);
Schedule::command('form_types:desactivar-cupo-lleno')->daily()->appendOutputTo($schedulerLog);

// ── Certificados automáticos de congreso (Fase 2 de sesiones) ───────────
// Corre después de eventos:cerrar-finalizados (mismo orden en este
// archivo) — depende de que un evento ya esté marcado 'closed' para
// procesarlo. Diario, no hay urgencia de minutos: el trigger es el
// cierre del evento, que en sí ya se evalúa una vez al día. Idempotente
// (ver CertificadoCongresoEnviado) — reintenta solo lo que falló ayer.
Schedule::command('certificados:enviar-congreso')->daily()->appendOutputTo($schedulerLog);

// ── Recordatorios de pago pendiente + reversión de cupo (§4 fase 4) ─────
// Orden importa: primero se manda el aviso de 15 días (si corresponde), la
// reversión se basa en cuándo se mandó ese aviso, no en el mismo día.
Schedule::command('notificaciones:recordatorio-pendientes')->daily()->appendOutputTo($schedulerLog);
Schedule::command('notificaciones:revertir-cupo')->daily()->appendOutputTo($schedulerLog);

// ── Lista de espera de kit/tallas/stock (11/08/2026) ────────────────────
// Después de revertir-cupo a propósito: una reversión por falta de pago es
// justo el tipo de hueco que la lista de espera debería detectar el mismo
// día. Notifica, no reserva (ver PRD-kit-tallas-stock-lista-espera.md) —
// idempotente, solo procesa filas `pendiente`.
Schedule::command('lista-espera:promover')->daily()->appendOutputTo($schedulerLog);

// Complementa al ciclo diario de arriba (que cuenta hacia atrás desde la
// fecha del evento) — este cubre el plazo corto de cada form_type
// (tiempo_expiracion_min, ej. 30 min para completar un pago QR), sin el
// cual un pending de un evento lejano podía "secuestrar" cupo por meses.
// Cada 5 min, no diario — el plazo típico se mide en minutos.
Schedule::command('notificaciones:expirar-pendientes')->everyFiveMinutes()->withoutOverlapping()->appendOutputTo($schedulerLog);

// Cobro real por SIP del monto adicional (26/08/2026) — ver
// PLAN-COBRO-SIP-ADICIONAL-26082026.md. Mismo criterio de cadencia que el
// de arriba (el plazo se mide en minutos, no en días); acá nunca hay cupo
// que liberar (ver ExpirarPagosAdicionalesAction), solo limpia el estado.
Schedule::command('notificaciones:expirar-pagos-adicionales')->everyFiveMinutes()->appendOutputTo($schedulerLog);

// Pago online del saldo pendiente — autoservicio (22/10/2026). Mismo
// criterio de cadencia que el de arriba (ventana de 60 min, medida en
// minutos, no en días).
Schedule::command('notificaciones:expirar-pagos-saldo')->everyFiveMinutes()->appendOutputTo($schedulerLog);

// Pagos tardíos (27/12/2026) — ver PLAN-PAGOS-TARDIOS-19122026.md §1. La
// cuenta Persona de una inscripción cancelada se borra a los 7 días, no al
// cancelar, para que un pago que llega tarde todavía la encuentre.
Schedule::command('personas:purgar-canceladas')->daily()->withoutOverlapping()->appendOutputTo($schedulerLog);

// ── Recordatorio de KIT para pagados (§4 fase 5) ────────────────────────
Schedule::command('notificaciones:recordatorio-kit')->daily()->appendOutputTo($schedulerLog);

// ── Reserva de cupo con seña: recordatorio de saldo pendiente (22/10/2026,
// pedido real del usuario) — un día antes de Evento::fechaLimiteSaldoReserva().
// Ver DEPLOY-CHECKLIST-RESERVA-CUPO-VIGENCIA-FECHA-LIMITE-22102026.md.
Schedule::command('notificaciones:recordatorio-saldo-pendiente')->daily()->appendOutputTo($schedulerLog);

// ── Reconciliación de correo de pago confirmado faltante (04/09/2026) ───
// Diagnóstico real en UAT: 55 inscripciones `paid` sin el correo, evento
// pagado vía Multipago cuyo proveedor actualiza `pago_status` con un
// UPDATE SQL directo (no pasa por RegistrationService::updatePaymentStatus(),
// el único lugar que dispara el correo) — un flujo externo que sigue activo,
// no un caso aislado. Diario alcanza (no es urgente en minutos como el QR
// pendiente); idempotente, correrlo de más nunca duplica nada.
Schedule::command('notificaciones:pago-confirmado-faltante')->daily()->appendOutputTo($schedulerLog);

// ── Pagos tardíos (27/12/2026) — PLAN-PAGOS-TARDIOS-19122026.md §2 ─────
// Cada 5 minutos: primero devuelve el corredor a las `paid` sin participante
// (UPDATE externo sobre una inscripción ya vencida, caso Navirun), después
// manda el comprobante que falte de los últimos 2 días. La corrida diaria
// completa de arriba se mantiene.
Schedule::command('pagos:recuperar-sin-participante')->everyFiveMinutes()->withoutOverlapping()->appendOutputTo($schedulerLog);
Schedule::command('notificaciones:pago-confirmado-faltante', ['--dias' => 2])->everyFiveMinutes()->withoutOverlapping()->appendOutputTo($schedulerLog);
// Cada hora: pregunta a la pasarela por las canceladas de los últimos 7 días
// y recupera las que sí se pagaron (aviso de la pasarela que nunca llegó).
Schedule::command('pagos:conciliar-canceladas')->hourly()->withoutOverlapping()->appendOutputTo($schedulerLog);

// ── SmartStand (25/09/2026, ampliado 29/09/2026) — reconciliación de expositores ──
// Dos casos: (1) inscripciones pagadas cuya cuenta nunca se creó — el alta
// automática entera puede fallar (ej. bug real en UAT: un archivo faltante
// en el deploy hizo que ProvisionarCuentaExpositorAction ni resolviera como
// clase) — y (2) cuentas ya creadas cuyo correo de acceso falló (SMTP caído
// dentro del callback de la pasarela). Diario alcanza; el comando ya ignora
// casos recién creados para no pisar un primer intento en curso.
Schedule::command('expositores:reenviar-credenciales-faltantes')->daily()->appendOutputTo($schedulerLog);
Schedule::command('expositores:reintentar-seguimientos')->daily()->appendOutputTo($schedulerLog);

// ── WhatsApp OpenWA / oficial (§2.5 fase 7, ampliado 08/10/2026) ──────────
// SendWhatsappMessageJob/SendWhatsappOficialMessageJob son ShouldQueue
// (QUEUE_CONNECTION=database) — sin un worker corriendo, los jobs se
// acumulan en la tabla `jobs` sin procesarse. En vez de una segunda línea
// de cron en cPanel para `queue:work`, se cuelga del mismo schedule:run que
// ya corre cada minuto. Antes cada 8 horas (aceptable para recordatorios
// diarios) — bajado a cada 15 minutos el 08/10/2026 porque el canal
// 'oficial' ahora también manda la confirmación de pago, que se espera
// casi inmediata (mismo criterio que el correo), no con horas de retraso.
Schedule::command('queue:work --stop-when-empty')->cron('*/15 * * * *')->appendOutputTo($schedulerLog);

// ── Marketing por gustos (§2.6/§6 fase 8) ───────────────────────────────
// Corre diario; el comando filtra internamente por el día del mes que
// corresponda a cada persona (dia_envio_marketing del organizador).
Schedule::command('notificaciones:marketing-mensual')->daily()->appendOutputTo($schedulerLog);

// ── Aviso de dashboard al organizador, 15 días antes del evento ─────────
// Corre diario; el comando filtra internamente por eventos "open" cuya
// fecha_inicio caiga exactamente 15 días en el futuro (idempotente vía
// evento_notifications, igual patrón que registration_notifications).
Schedule::command('notificaciones:recordatorio-dashboard-organizador')->daily()->appendOutputTo($schedulerLog);

// ── Backup diario de la BD a Google Drive (panel /ops/backups) ──────────
// backup:clean corre después para no purgar el backup recién creado —
// su estrategia de retención (config/backup.php) nunca borra el más
// reciente de todos modos, pero mantiene el orden lógico.
Schedule::command('backup:run --only-db')->daily()->appendOutputTo($schedulerLog);
Schedule::command('backup:clean')->daily()->appendOutputTo($schedulerLog);

// ── Sync periódico (pull) de participantes de eventos con fuente externa
// propia (17/09/2026) — a diferencia del webhook de COLABIOCLI (push, sin
// programación acá), acá SOMOS nosotros quienes llamamos a la fuente.
// Primer `->hourly()` de esta app (el resto usa daily/everyFiveMinutes) —
// el propio comando recorre todas las EventoSyncExternoConfig activas, una
// fuente que falla no frena a las demás.
Schedule::command('participantes-externos:sincronizar-fuentes')
    ->hourly()
    ->withoutOverlapping()
    ->appendOutputTo($schedulerLog);

// Recordatorio de manilla, Congreso de Oftalmología (22-23/10/2026) — ya se
// mandó (288 enviados, confirmado en UAT 23/10 13:54) y se sacó el
// Schedule::call de acá. Quedan como referencia: app/Mail/RecordatorioManillaOftalmologiaMail.php,
// app/Actions/EnviarRecordatorioManillaOftalmologiaAction.php,
// app/Console/Commands/RecordatorioManillaOftalmologia.php (uso manual).
