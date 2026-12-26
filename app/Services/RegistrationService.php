<?php

namespace App\Services;

use App\Models\Participante;
use App\Models\FormType;
use App\Models\Persona;
use App\Models\PagoTardio;
use App\Models\PromoCode;
use App\Models\PromoCodeUsage;
use App\Models\Souvenir;
use App\Models\SouvenirParticipante;
use App\Models\Registration;
use App\Models\ContactoEmergenciaParticipante;
use App\Models\Answer;
// Congresos con talleres (25/08/2026) — bug real preexistente: estos 3
// imports nunca existieron, así que el bloque `if (!empty($data['talleres']))`
// de createParticipantFromData() de abajo (usado por los flujos de EDICIÓN,
// ActualizarInscripcionAction/ActualizarInscripcionPagadaAction) nunca
// pudo haber funcionado — tiraba "Class App\Services\Evento not found" en
// cuanto alguien intentaba agregar un taller al editar una inscripción
// existente. La creación de una inscripción NUEVA con talleres usa otra
// ruta de código (CrearInscripcionAction), por eso nunca se notó. Hallado
// al escribir tests para agregar talleres a una inscripción pagada.
use App\Models\Evento;
use App\Actions\PurgarDatosPersonaCanceladaAction;
use App\Actions\RecuperarPagoTardioAction;
use App\Models\SesionCongreso;
use App\Models\ParticipanteTallerSesion;
use App\Support\DisponibilidadItemData;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
class RegistrationService
{
    public function __construct(
        private readonly NotificacionService $notificaciones
    ) {
    }

    /**
     * Cuenta los participantes de inscripciones vigentes (ni canceladas ni
     * fallidas) de este form_type y, si ya alcanzaron el cupo_total, lo
     * desactiva (activo = 0) para que deje de ofrecerse en el frontend.
     * Es una desactivación, nunca una reactivación: si alguien cancela y
     * libera cupo, reactivar `activo` es una decisión manual del organizador.
     *
     * Público (no privado) porque además del chequeo "en caliente" de
     * create()/update()/updatePaidRegistration() acá abajo, también lo
     * reusa App\Actions\SweepFormTypesCupoLlenoAction (la red de seguridad
     * diaria) — colaborador compartido, no se duplica la regla.
     */
    public function deactivateFormTypeIfCupoLleno(int $formTypeId): void
    {
        $formType = FormType::find($formTypeId);

        if (!$formType || !$formType->activo) {
            return;
        }

        if ($formType->inscritosVigentes() >= $formType->cupo_total) {
            $formType->update(['activo' => false]);
        }
    }

    /**
     * Buscar por referencia.
     */
    public function findByReference(
        string $reference
    ): Registration {

        $registration = Registration::where(
            'referencia',
            $reference
        )->first();

        if (!$registration) {
            throw new ModelNotFoundException(
                "No existe la referencia {$reference}"
            );
        }

        return $this->loadRelations(
            $registration
        );
    }

    /**
     * Actualizar estado del pago.
     */
    public function updatePaymentStatus(
        string $reference,
        string $status
    ): Registration {

        $registration = Registration::where(
            'referencia',
            $reference
        )->firstOrFail();

        // Idempotencia (03/09/2026) — bug real en UAT: este método nunca
        // chequeaba si el estado YA era el que se está pidiendo, así que
        // un webhook de pago reintentado (o el webhook + el polling del
        // frontend detectando el mismo pago casi al mismo tiempo)
        // disparaba notificarPagoConfirmado() de nuevo cada vez —
        // NotificacionService ya es idempotente de verdad ahora (ver
        // reservarNotificacion()), pero evitar el UPDATE/la llamada
        // redundante acá también reduce la ventana de carrera en vez de
        // depender solo de que el otro lado la resuelva.
        if ($registration->pago_status === $status) {
            return $this->loadRelations($registration);
        }

        // Bug real (12/09/2026, caso real LA-6EF627D3, evento Naranjillo
        // Ultra Trail) — un webhook de Multipago llegó DESPUÉS de que
        // ExpirarInscripcionesPendientesAction ya había cancelado la
        // inscripción por falta de pago dentro del plazo: cupo revertido,
        // correo de "cupo revertido" enviado, y el Participante ya
        // PURGADO (PurgarDatosPersonaCanceladaAction, evento con
        // mantener_datos_persona=false). El endpoint de callback de
        // pasarela (RegistrationController::updatePayment(), sin auth
        // propia) no tenía ningún guardia de transición de estado — a
        // diferencia de TODOS los demás llamadores de este método con
        // 'paid' (CajaController::cobrarPendiente(),
        // OrganizadorDashboardController::confirmarPagoSitio(),
        // RegistrationController::confirmarPagoManual()), que ya exigen
        // pago_status==='pending' ANTES de llamar. Se cierra acá, en el
        // colaborador compartido, para proteger también al único
        // llamador que no se autoprotegía — sin esto, la pasarela
        // terminaba marcando 'paid' una inscripción sin ningún
        // participante: el dinero entró de verdad, pero el registro
        // quedó vacío, sin forma de que el organizador supiera quién
        // pagó qué.
        //
        // No se relanza como excepción (rompería el 200 que la pasarela
        // espera y dispararía reintentos inútiles) — la plata YA entró,
        // esto no es un error transitorio que un reintento vaya a
        // resolver, es un caso que necesita reconciliación manual. Se
        // loguea en CRITICAL para que quede visible, y la inscripción se
        // queda tal cual estaba (cancelada/fallida) en vez de mentir con
        // un 'paid' fantasma sin participantes.
        if ($status === 'paid' && in_array($registration->pago_status, ['cancelled', 'failed'], true)) {
            Log::critical('pago-tardio-sobre-inscripcion-ya-cancelada', [
                'referencia'       => $registration->referencia,
                'registration_id'  => $registration->id,
                'evento_id'        => $registration->evento_id,
                'evento_nombre'    => $registration->evento_nombre,
                'tipo_pago'        => $registration->tipo_pago,
                'pay_order_number' => $registration->pay_order_number,
                'estado_anterior'  => $registration->pago_status,
            ]);

            // Pagos tardíos (27/12/2026) — ver RecuperarPagoTardioAction y
            // PLAN-PAGOS-TARDIOS-19122026.md §2. Si el corredor se puede
            // recuperar (tiene copia o sigue estando, no es una anulada en
            // Caja ni un pago doble), sigue el camino normal a 'paid' de
            // abajo: comprobante, seña y aviso. Si no, queda como estaba y
            // el caso le llega al organizador y al equipo.
            $caso = app(RecuperarPagoTardioAction::class)->handle($registration, 'webhook');
            if (!$caso || $caso->resultado !== PagoTardio::RECUPERADO) {
                return $this->loadRelations($registration);
            }

            $registration->refresh();
        }

        $updates = ['pago_status' => $status];

        // Reserva de cupo con seña (21/10/2026) — rastro del cobro online
        // de la reserva, una sola vez, acá (el único lugar que confirma un
        // pago online). saldo_pendiente NO se toca: sigue siendo lo que
        // falta cobrar hasta que Caja lo cobre con cobrarSaldo().
        if ($status === 'paid' && (float) $registration->saldo_pendiente > 0) {
            $updates['monto_reserva_cobrado'] = round(
                (float) ($registration->totals?->grand_total ?? 0) - (float) $registration->saldo_pendiente,
                2
            );
            $updates['reserva_pagada_at'] = now();
        }

        $registration->update($updates);

        if ($status === 'paid') {
            $this->notificaciones->notificarPagoConfirmado($registration);
        } elseif ($status === 'cancelled') {
            // Cubre tanto la reversión automática de cupo (comando
            // notificaciones:revertir-cupo) como una cancelación manual vía
            // este mismo endpoint — cualquier transición a cancelled avisa.
            $this->notificaciones->notificarReversionCupo($registration);
            // Purgar datos de Persona/Participante (01/09/2026) — DESPUÉS
            // del aviso de arriba, que todavía necesita el correo del
            // participante. Ver PurgarDatosPersonaCanceladaAction — solo
            // borra algo si eventos.mantener_datos_persona está apagado.
            app(PurgarDatosPersonaCanceladaAction::class)->handle($registration);
        }

        return $this->loadRelations(
            $registration
        );
    }

    /**
     * Eliminar inscripción.
     */
    public function delete(
        string $reference
    ): void {

        $registration = Registration::where(
            'referencia',
            $reference
        )->firstOrFail();

        $registration->delete();
    }

    /**
     * Crear participante desde array raw (para actualización) — colaborador
     * compartido por App\Actions\ActualizarInscripcionAction y
     * App\Actions\ActualizarInscripcionPagadaAction.
     *
     * $snapshotTalleresPrevios (12/10/2026, combos de talleres) — keyed por
     * `sesion_congreso_id`, con `unit_price`/`discount`/`total`/
     * `taller_combo_id` de las filas de `participante_taller_sesion` que
     * YA EXISTÍAN antes de esta edición (si alguna). Vacío por default:
     * ActualizarInscripcionAction (inscripción pendiente, nada cobrado
     * todavía) no lo necesita y no lo pasa — ahí se recalcula libremente
     * todo el conjunto en cada guardado, combos incluidos. Solo
     * ActualizarInscripcionPagadaAction lo pasa: las sesiones presentes en
     * este snapshot se re-insertan TAL CUAL (nunca se recalcula su precio
     * ni se las deja entrar al matching de combos), y quedan totalmente
     * excluidas del pool que sí ve ResolverCombosTallerAction — así un
     * combo nunca puede nacer "a medias" con algo ya cobrado de una
     * edición anterior. Ver ResolverCombosTallerAction.
     */
    public function createParticipantFromData(Registration $registration, array $data, array $snapshotTalleresPrevios = []): void
    {
        $promoUsageId = $this->consumePromoCode($registration->evento_id, $data['promoCodigo'] ?? '', $registration->id, $registration->form_types_id);

        $birth = $data['nacimiento'];

        // Categoría = nombre del form_type para staff/ponente/expositor
        // (13/10/2026, mismo criterio que CrearInscripcionAction::createParticipant()
        // — ver comentario ahí) — autoritativo acá también, cubre ediciones
        // desde Caja y desde el formulario público.
        $formType = FormType::find($registration->form_types_id);
        $categoria = ($formType && !$formType->requiere_categoria) ? $formType->name : $data['categoria'];

        $participant = Participante::create([
            'registration_id'  => $registration->id,
            'nombre'           => $data['nombre'],
            'apellido'         => $data['apellido'],
            'alias'            => $data['alias'] ?? '',
            'genero'           => $data['genero'] ?? 'Masculino',
            'tipo_documento'   => $data['tipoDocumento'] ?? 'DNI',
            'numero_documento' => $data['numeroDocumento'],
            'polera'           => $data['polera'] ?? '',
            'precio_polera'    => $data['precioPolera'] ?? 0,
            'fecha_nacimiento' => sprintf('%04d-%02d-%02d', $birth['anio'], $birth['mes'], $birth['dia']),
            'edad'             => $data['edad'],
            'correo'           => $data['correo'],
            'direccion'        => $data['direccion'] ?? '',
            'ciudad'           => $data['ciudad'] ?? '',
            'pais'             => $data['pais'] ?? '',
            'telefono'         => $data['telefono'] ?? '',
            'categoria'        => $categoria,
            'equipo_id'        => $data['equipoId'] ?? null,
            'quiere_delivery'  => $data['quiereDelivery'] ?? false,
            'estado_delivery'  => ($data['quiereDelivery'] ?? false) ? 'pendiente' : null,
            // Mapa de ubicación (12/08/2026) — mismo criterio que
            // CrearInscripcionAction: solo se guarda el pin si pidió
            // delivery.
            'delivery_lat'     => ($data['quiereDelivery'] ?? false) ? ($data['deliveryLat'] ?? null) : null,
            'delivery_lng'     => ($data['quiereDelivery'] ?? false) ? ($data['deliveryLng'] ?? null) : null,
            'precio_categoria' => $data['precioCategoria'],
            'donacion'         => $data['donacion'] ?? 0,
            'promo_descuento'  => $data['promoDescuento'] ?? 0,
            'promo_codigo'     => $data['promoCodigo'] ?? '',
            'subtotal'         => $data['subtotal'],
        ]);

        // Multi-uso (13/09/2026) — completa la fila de PromoCodeUsage
        // creada en consumePromoCode() (arriba, ANTES de que este
        // Participante existiera) con el id real y el monto que terminó
        // aplicándosele. El monto se copia tal cual, nunca se recalcula
        // acá — fuera de alcance de esta feature.
        if ($promoUsageId !== null) {
            PromoCodeUsage::whereKey($promoUsageId)->update([
                'participante_id'  => $participant->id,
                'monto_descontado' => $participant->promo_descuento,
            ]);
        }

        // Caja para eventos tipo congreso (20/08/2026) — puede llegar
        // vacío; el contacto de emergencia dejó de ser obligatorio
        // incondicionalmente (31/08/2026), ver
        // PLAN-GENERO-CATALOGO-CAMPOS-OPCIONALES-31082026.md.
        $emergency = $data['contacto_emergencia'] ?? [];
        ContactoEmergenciaParticipante::create([
            'participante_id' => $participant->id,
            'nombre'          => $emergency['nombre'] ?? '',
            'celular'         => $emergency['celular'] ?? '',
            'relacion'        => $emergency['relacion'] ?? '',
        ]);

        foreach ($data['souvenirs'] ?? [] as $souvenir) {
            SouvenirParticipante::create([
                'participante_id' => $participant->id,
                'souvenir_id'     => $souvenir['id'],
                'nombre'          => $souvenir['nombre'],
                'precio'          => $souvenir['precio'],
                // Kit/tallas/stock (11/08/2026, revalidación agregada
                // 13/08/2026 — ver PLAN-STOCK-SOUVENIRS-SIMPLES-13082026.md
                // punto 2) — el stock ya se revalidó para todo el request
                // en validateStockForParticipants(), llamado por
                // ActualizarInscripcionAction/ActualizarInscripcionPagadaAction
                // antes de este loop.
                'talla'           => $souvenir['talla'] ?? null,
                'sexo'            => $souvenir['sexo'] ?? null,
            ]);
        }

        $this->injectSouvenirsInvisibles(
            $participant,
            $registration->form_types_id,
            array_map(fn ($s) => (int) $s['id'], $data['souvenirs'] ?? [])
        );

        foreach ($data['answers'] ?? [] as $answer) {
            Answer::create([
                'form_types_id'   => $answer['form_types_id'],
                'question_id'     => $answer['question_id'],
                'participante_id' => $participant->id,
                'value'           => $answer['value'],
            ]);
        }

        // Congresos con talleres (18/08/2026) — ver
        // brain/PLAN-CONGRESOS-TALLERES-HORARIOS-IMPLEMENTACION.md.
        // Misma lógica que CrearInscripcionAction: el cliente solo manda
        // IDs, el backend recalcula el precio efectivo server-side y
        // persiste el snapshot. La validación de pertenencia / duplicado /
        // solape / capacidad / requeridos ya se hizo arriba en
        // ActualizarInscripcionAction (antes del `participants()->delete()`)
        // o se hace en ActualizarInscripcionPagadaAction.
        if (! empty($data['talleres'])) {
            $evento = Evento::find($registration->evento_id);

            $sesionesPorId = [];
            $nuevas = [];
            foreach ($data['talleres'] as $tallerSel) {
                $sesion = SesionCongreso::with('taller')
                    ->where('id', $tallerSel['sesion_congreso_id'])
                    ->where('evento_id', $registration->evento_id)
                    ->first();

                if (! $sesion || ! $sesion->taller_id) {
                    continue; // defensa silenciosa; validación ya corrió
                }

                $sesionesPorId[$sesion->id] = $sesion;

                // Nunca retroactivo (12/10/2026) — si esta sesión ya
                // existía antes de esta edición, queda afuera del pool de
                // combos (más abajo se re-inserta tal cual, sin recalcular
                // nada). Solo las genuinamente nuevas en esta llamada
                // entran al matching.
                if (! isset($snapshotTalleresPrevios[$sesion->id])) {
                    $nuevas[] = [
                        'sesionId'  => $sesion->id,
                        'tallerId'  => $sesion->taller_id,
                        'unitPrice' => \App\Support\Taller\ResolverPrecioTallerData::unitPrice($sesion->taller, $sesion, $evento, isset($data['categoria']) ? (string) $data['categoria'] : null),
                    ];
                }
            }

            $resueltasPorSesion = collect(\App\Support\Taller\ResolverCombosTallerAction::resolver($nuevas, $evento, isset($data['categoria']) ? (string) $data['categoria'] : null))
                ->keyBy('sesionId');

            foreach ($sesionesPorId as $sesionId => $sesion) {
                $previa = $snapshotTalleresPrevios[$sesionId] ?? null;

                if ($previa !== null) {
                    ParticipanteTallerSesion::create([
                        'participante_id'     => $participant->id,
                        'sesion_congreso_id'  => $sesionId,
                        'taller_id'           => $sesion->taller_id,
                        'unit_price'          => $previa['unit_price'],
                        'discount'            => $previa['discount'],
                        'total'               => $previa['total'],
                        'taller_combo_id'     => $previa['taller_combo_id'],
                    ]);

                    continue;
                }

                $r = $resueltasPorSesion[$sesionId];

                ParticipanteTallerSesion::create([
                    'participante_id'     => $participant->id,
                    'sesion_congreso_id'  => $sesionId,
                    'taller_id'           => $sesion->taller_id,
                    'unit_price'          => $r['unitPrice'],
                    'discount'            => $r['discount'],
                    'total'               => $r['total'],
                    'taller_combo_id'     => $r['tallerComboId'],
                ]);
            }
        }
    }

    /**
     * Souvenirs invisibles para el participante (22/08/2026) — un souvenir
     * de `form_type` con `visible_participante=false` nunca aparece en el
     * formulario de inscripción (ver `EventoController::show()`, que ya
     * lo filtra del JSON público), así que el cliente JAMÁS puede
     * mandarlo en `souvenirs[]` — por diseño, no por bug. Se asigna acá,
     * server-side, a TODOS los participantes de ese form_type, siempre
     * sin costo (bundled en el precio del form_type, mismo criterio que
     * un `incluido=true` visible) — nunca se le cobra a nadie algo que no
     * eligió ni vio.
     *
     * Compartido por `RegistrationService::createParticipantFromData()`
     * (update/update-paid) y `CrearInscripcionAction::createParticipant()`
     * (store) — las dos rutas de creación de un `Participante` existentes
     * hoy, con formas de dato distintas (array crudo vs `ParticipantDTO`),
     * por eso el caller arma `$idsYaAsignados` a su manera y le pasa la
     * lista ya resuelta acá, en vez de reimplementar el filtrado dos veces.
     *
     * Talla/sexo siempre null: no hay elección posible en un ítem que
     * nadie ve, así que no aplica stock por combinación — ver
     * StoreSouvenirRequest::withValidator(), que ya rechaza
     * requiere_talla/requiere_sexo=true en un souvenir invisible.
     *
     * @param int[] $idsYaAsignados IDs de souvenir que el participante ya
     *   trae en su payload — evita duplicar si en algún momento dejara de
     *   ser invisible y el cliente lo mandara también.
     */
    public function injectSouvenirsInvisibles(Participante $participant, int $formTypeId, array $idsYaAsignados): void
    {
        $invisibles = Souvenir::where('form_types_id', $formTypeId)
            ->where('visible_participante', false)
            ->whereNotIn('id', $idsYaAsignados)
            ->get();

        foreach ($invisibles as $souvenir) {
            SouvenirParticipante::create([
                'participante_id' => $participant->id,
                'souvenir_id'     => $souvenir->id,
                'nombre'          => $souvenir->name,
                'precio'          => 0,
                'talla'           => null,
                'sexo'            => null,
            ]);
        }
    }

    /**
     * Validar que no hayan documentos duplicados en el request de
     * actualización — colaborador compartido por
     * App\Actions\ActualizarInscripcionAction y
     * App\Actions\ActualizarInscripcionPagadaAction.
     */
    public function validateDuplicateParticipantsFromData(array $data): void
    {
        $documents = [];

        foreach ($data['participantes'] as $participant) {
            $key = ($participant['tipoDocumento'] ?? 'DNI') . '-' . $participant['numeroDocumento'];
            if (isset($documents[$key])) {
                throw new \DomainException(
                    "El participante con documento {$participant['numeroDocumento']} está repetido en la solicitud."
                );
            }
            $documents[$key] = true;
        }
    }

    /**
     * Revalida stock de los ítems del kit elegidos en una edición de
     * inscripción — colaborador compartido por
     * App\Actions\ActualizarInscripcionAction y
     * App\Actions\ActualizarInscripcionPagadaAction (13/08/2026, ver
     * PLAN-STOCK-SOUVENIRS-SIMPLES-13082026.md punto 2).
     *
     * Antes de este cambio, `createParticipantFromData()` recreaba los
     * `SouvenirParticipante` de la edición sin volver a chequear stock —
     * a diferencia de App\Actions\CrearInscripcionAction, que sí lo hace
     * al crear. Reusa el mismo cálculo/lock (DisponibilidadItemData) para
     * no duplicar la regla.
     *
     * Debe llamarse **después** de borrar los participantes viejos de
     * esta misma inscripción (`$registration->participants()->delete()`)
     * y **antes** de recrearlos — así el propio consumo actual del
     * participante no se cuenta dos veces contra el stock (no hace falta
     * excluirlo a mano: para el momento de este chequeo, sus filas viejas
     * de `souvenir_participantes` ya no existen). Si la validación falla,
     * la excepción revierte también esos deletes porque todo corre dentro
     * de la misma transacción de quien llama.
     *
     * @param array<int, array{souvenirs?: array<int, array{id:int, talla?:?string, sexo?:?string}>}> $participantesData
     */
    public function validateStockForParticipants(array $participantesData): void
    {
        $selecciones = [];

        foreach ($participantesData as $participante) {
            foreach ($participante['souvenirs'] ?? [] as $souvenir) {
                $selecciones[] = [
                    'souvenir_id' => $souvenir['id'],
                    'talla' => $souvenir['talla'] ?? null,
                    'sexo' => $souvenir['sexo'] ?? null,
                ];
            }
        }

        DisponibilidadItemData::validarDemandaOFail(
            DisponibilidadItemData::agregarDemanda($selecciones)
        );
    }

    /**
     * Marca un uso de un código de promoción para esta inscripción, o lanza
     * si ya se agotó (`times_used >= max_uses`). lockForUpdate() dentro de
     * la transacción de quien llama (App\Actions\CrearInscripcionAction/
     * ActualizarInscripcionAction/ActualizarInscripcionPagadaAction) evita
     * que dos inscripciones simultáneas agoten el mismo código a la vez.
     * Público — colaborador compartido por las 3 Actions.
     *
     * `$formTypeId` es nuevo (09/08): `hasPromoCode` vive en `form_types`,
     * no en `eventos` — defensa en profundidad, nunca confiar solo en que
     * elascenso/event o elascenso-blade ya lo validaron antes de llamar
     * acá.
     *
     * Multi-uso (13/09/2026) — antes esto era un booleano `usado` +
     * `registration_id` (un código, una inscripción dueña). Ahora es un
     * contador (`times_used`/`max_uses`); `usado` se mantiene físicamente
     * pero pasa a significar "agotado" (recalculado acá mismo), para que
     * los 3 lectores existentes de ese campo (admin-eventos,
     * elascenso/event, PromoCodeController::promoCode()) seguir
     * funcionando sin cambios. Decisión confirmada: cada PARTICIPANTE que
     * aplica el código cuenta como un uso, sin importar si comparte
     * inscripción con otros — por eso esto se sigue llamando una vez por
     * participante (mismo call site de siempre), y ya no hay excepción
     * para "misma inscripción reaplicando el código".
     *
     * `registration_id` en `promo_codes` deja de autorizar nada (nada fuera
     * de este servicio y de `PromoCodeController::destroy()` lo lee) — se
     * mantiene solo como una miga de "última inscripción que lo tocó".
     *
     * Devuelve el id de la fila de `PromoCodeUsage` creada (o `null` si no
     * había código que consumir) para que el caller pueda completar
     * `participante_id`/`monto_descontado` una vez que el Participante
     * exista — `consumePromoCode()` se llama ANTES de `Participante::create()`
     * en ambos call sites, mismo orden que siempre tuvo este método.
     */
    public function consumePromoCode(int $eventId, string $promoCodigo, int $registrationId, int $formTypeId): ?int
    {
        $promoCodigo = trim($promoCodigo);
        if ($promoCodigo === '') return null;

        $formType = FormType::find($formTypeId);
        if (! $formType?->has_promo_code) {
            throw new \DomainException('Este tipo de formulario no admite códigos promocionales.');
        }

        // BINARY para que la comparación sea case-sensitive igual que en
        // PromoCodeController::promoCode() — la columna tiene collation
        // case-insensitive por defecto.
        $promo = PromoCode::where('event_id', $eventId)
            ->whereRaw('BINARY promo_code = ?', [$promoCodigo])
            ->lockForUpdate()
            ->first();

        // Si no existe, ya debería haberse rechazado aguas arriba en
        // elascenso/event (_registro_validacion.php) — acá no bloqueamos por
        // un código desconocido, solo por uno ya agotado.
        if (!$promo) return null;

        if ($promo->times_used >= $promo->max_uses) {
            throw new \DomainException('Este código de promoción ya fue utilizado.');
        }

        $promo->times_used++;
        $promo->usado = $promo->times_used >= $promo->max_uses; // "agotado"
        $promo->registration_id = $registrationId; // miga, ya no autoriza nada
        $promo->save();

        return PromoCodeUsage::create([
            'promo_code_id'   => $promo->id,
            'registration_id' => $registrationId,
            'used_at'         => now(),
        ])->id;
    }

    /**
     * Libera los usos de promo code que una inscripción tiene consumidos —
     * se llama antes de recrear sus participantes en
     * App\Actions\ActualizarInscripcionAction/ActualizarInscripcionPagadaAction,
     * para no rechazarla a sí misma si mantiene el mismo código y para
     * liberar cupo si lo cambia o lo quita.
     *
     * Multi-uso (13/09/2026) — libera exactamente los `PromoCodeUsage` que
     * esta inscripción posee (puede tener varios: distintos códigos, o el
     * mismo código usado por varios de sus participantes) y decrementa
     * `times_used` en esa cantidad exacta por código, en vez de un reset
     * ciego a `usado=false`. Como las 2 Actions de edición borran y
     * recrean TODOS los participantes en cada edición, "liberar todo lo
     * que esta inscripción tenía + dejar que el loop de recreación
     * reconsuma solo lo que sigue presente" ya resuelve, sin lógica de
     * diff adicional: mismo código = libera y reconsume neto cero; código
     * distinto = libera el viejo; participante sacado = ese cupo no se
     * re-consume; participante agregado = un consumo más.
     */
    public function releasePromoCodes(int $registrationId): void
    {
        $counts = PromoCodeUsage::where('registration_id', $registrationId)
            ->selectRaw('promo_code_id, count(*) as c')
            ->groupBy('promo_code_id')
            ->pluck('c', 'promo_code_id');

        foreach ($counts as $promoCodeId => $count) {
            $promo = PromoCode::whereKey($promoCodeId)->lockForUpdate()->first();
            if (!$promo) continue;

            $promo->times_used = max(0, $promo->times_used - $count);
            $promo->usado = $promo->times_used >= $promo->max_uses;
            if ($promo->registration_id === $registrationId) {
                $promo->registration_id = null;
            }
            $promo->save();
        }

        PromoCodeUsage::where('registration_id', $registrationId)->delete();
    }

    /**
     * Cargar relaciones — colaborador compartido por las 3 Actions de
     * inscripción y por findByReference()/updatePaymentStatus() acá abajo.
     */
    public function loadRelations(
        Registration $registration
    ): Registration {

        return $registration->load([
           'totals',
           'participants.contactoEmergenciaParticipante',
           'participants.souvenirParticipante',
           'participants.answers',
           // Cobro real por SIP del monto adicional (26/08/2026) —
           // agregado acá (colaborador compartido) para que
           // PagoAdicionalController::show()/ConfirmarPagoAdicionalAction
           // devuelvan el taller recién agregado sin otra llamada aparte;
           // ParticipanteResource::talleres usa whenLoaded(), así que sin
           // esto el campo queda ausente en la respuesta. Puramente
           // aditivo para los demás llamadores (CrearInscripcionAction,
           // ActualizarInscripcionAction, ActualizarInscripcionPagadaAction)
           // — mismo criterio que ya usan mine()/lookupRegistration().
           'participants.talleresSesiones.sesionCongreso',
           'participants.talleresSesiones.taller',
        ]);
    }

    /**
     * Sincronizar participantes como personas.
     * Crea o actualiza una Persona por cada participante de la inscripción.
     * El password es el número de documento.
     *
     * Público — colaborador compartido por las 3 Actions de inscripción
     * (Crear/Actualizar/ActualizarPagada).
     */
    public function syncPersonas(Registration $registration): void
    {
        $participants = $registration->load('participants')->participants;

        // Género/fecha de nacimiento ocultos por form_type (26/09/2026, ej.
        // "empresa expositora"): el participante guarda valores neutros
        // ('Otro' / 1900-01-01) porque las columnas son NOT NULL. Esos
        // neutros NO deben pisar el dato real de una Persona que ya exista.
        $ocultos = FormType::whereKey($registration->form_types_id)->value('campos_ocultos') ?? [];
        $ocultos = is_array($ocultos) ? $ocultos : (json_decode((string) $ocultos, true) ?: []);

        foreach ($participants as $participante) {
            try {
                // Bug real (01/09/2026, reportado por el usuario: "no se
                // pudo completar el registro, intenta nuevamente" en un
                // caso real) — `numero_documento` NO tiene constraint
                // único en `personas` (solo `email` lo tiene), así que
                // pueden existir 2 cuentas distintas con el mismo
                // documento y emails distintos (dato real encontrado:
                // personas 90013/90153, mismo numero_documento). El
                // `where(...)->orWhere(...)->first()` de antes podía
                // matchear la cuenta EQUIVOCADA (por documento) y después
                // intentar pisarle el email con uno que ya era de la
                // OTRA cuenta — reventaba el UNIQUE de `personas.email`
                // dentro de la misma transacción que crea la inscripción,
                // así que la inscripción entera se revertía por un
                // problema de una tabla secundaria/derivada. Se prioriza
                // matchear por `email` (el único campo realmente único)
                // antes que por `numero_documento`.
                $persona = Persona::where('email', $participante->correo)->first()
                    ?? Persona::where('numero_documento', $participante->numero_documento)->first();

                $data = [
                    'tipo_documento'   => $participante->tipo_documento,
                    'nombre'           => $participante->nombre,
                    'apellido'         => $participante->apellido,
                    'alias'            => $participante->alias,
                    'sexo'             => $participante->genero,
                    'email'            => $participante->correo,
                    'correo'           => $participante->correo,
                    'password'         => Hash::make($participante->numero_documento),
                    'direccion'        => $participante->direccion,
                    'ciudad'           => $participante->ciudad,
                    'telefono'         => $participante->telefono,
                    'celular'          => $participante->telefono,
                    'fecha_nacimiento' => $participante->fecha_nacimiento,
                ];

                if ($persona) {
                    if (in_array('genero', $ocultos, true)) {
                        unset($data['sexo']);
                    }
                    if (in_array('nacimiento', $ocultos, true)) {
                        unset($data['fecha_nacimiento']);
                    }
                    // Apellido oculto (ej. empresa expositora): el participante
                    // guarda '-' y no debe pisar el apellido real de la Persona.
                    if (in_array('apellido', $ocultos, true)) {
                        unset($data['apellido']);
                    }
                    $persona->update($data);
                } else {
                    Persona::create(array_merge($data, [
                        'numero_documento' => $participante->numero_documento,
                        'token'            => Str::random(40),
                    ]));
                }
            } catch (\Throwable $e) {
                // `Persona` es una cuenta derivada (login/historial), NUNCA
                // la fuente de verdad de la inscripción — un problema acá
                // (ej. el choque de arriba, u otro caso no previsto) no
                // debe tumbar un registro real. Se loguea para poder
                // limpiar los datos duplicados a mano, no se relanza.
                Log::warning('sync-personas-fallo', [
                    'registration_id' => $registration->id,
                    'referencia'      => $registration->referencia,
                    'participante_id' => $participante->id,
                    'numero_documento'=> $participante->numero_documento,
                    'correo'          => $participante->correo,
                    'error'           => $e->getMessage(),
                ]);
            }
        }
    }

    /**
     * Buscar inscripción por credenciales de persona, evento y form_type.
     * Retorna la inscripción o solo los datos de la persona.
     */
    public function lookupRegistration(
        string $email,
        string $password,
        int $eventoId,
        int $formTypeId
    ): array {

        $persona = Persona::where('email', $email)->first();

        if (!$persona || !Hash::check($password, $persona->password)) {
            throw new \DomainException('Credenciales inválidas.');
        }

        $registration = Registration::with([
                'totals',
                'participants.contactoEmergenciaParticipante',
                'participants.souvenirParticipante',
                'participants.answers',
                // Mismo bug/fix que RegistrationController::mine() (26/08/2026)
                // — sin esto, el participante nunca ve marcado el taller que
                // ya tenía al reingresar por el login embebido del formulario.
                'participants.talleresSesiones.sesionCongreso',
                'participants.talleresSesiones.taller',
            ])
            ->where('evento_id', $eventoId)
            ->where('form_types_id', $formTypeId)
            ->whereHas('participants', function ($q) use ($persona) {
                $q->where('numero_documento', $persona->numero_documento)
                  ->orWhere('correo', $persona->email);
            })
            ->orderByDesc('fecha')
            ->first();

        if ($registration) {
            return [
                'type' => 'registration',
                'data' => $registration,
            ];
        }

        $token = $persona->createToken('auth-token')->plainTextToken;

        return [
            'type'   => 'persona',
            'data'   => $persona->load('contactoEmergencia'),
            'token'  => $token,
        ];
    }
}