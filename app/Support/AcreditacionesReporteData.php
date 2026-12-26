<?php

namespace App\Support;

use App\Models\AdminAuditLog;
use App\Models\Evento;
use App\Models\Participante;
use App\Models\ParticipanteTallerSesion;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * Reporte/dashboard de acreditaciones (check-in) de un evento — pedido
 * real del organizador (28/10/2026): saber cuántas acreditaciones se
 * hicieron por evento, contra cuántos participantes pagados (los únicos
 * acreditables, ver CheckinParticipanteAction), con desglose por
 * categoría, ritmo por hora y últimos acreditados.
 *
 * A propósito SOLO cubre la acreditación general del evento
 * (`participantes.checked_in_at`) — la asistencia por sesión de congreso
 * (tabla `asistencia_sesion`) queda fuera de este reporte (decisión del
 * usuario, 28/10/2026); esa ya tiene su propio reporte de concurrencia
 * (`AsistenciaSesionController::reporte` / `GET /event/{e}/sesiones-reporte`).
 */
class AcreditacionesReporteData
{
    public static function paraEvento(Evento $evento): array
    {
        $participantes = Participante::query()
            ->whereHas('registration', fn (Builder $q) => $q->where('evento_id', $evento->id))
            ->with([
                'registration:id,referencia,pago_status',
                // Título del taller/sesión inscrito para el CSV de acreditados
                // (13/11/2026) — pedido del usuario: en la descarga se ve qué
                // taller o sesión tiene cada acreditado.
                'talleresSesiones.taller',
                'talleresSesiones.sesionCongreso',
            ])
            ->get();

        // Acreditables = solo pagados (mismo gate server-side que aplica
        // CheckinParticipanteAction al hacer el check-in) — un
        // pendiente/cancelado/fallido nunca va a tener checked_in_at, así
        // que contarlos como "pendientes de acreditar" solo ensuciaría el
        // porcentaje real de avance del día.
        $pagados = $participantes->filter(fn (Participante $p) => $p->registration->pago_status === 'paid');
        $acreditados = $pagados->filter(fn (Participante $p) => $p->checked_in_at !== null);

        $nombresCategorias = $evento->categories()->pluck('name', 'id');

        return [
            'totales'            => self::totales($pagados, $acreditados, $participantes->count()),
            'porCategoria'       => self::porCategoria($pagados, $acreditados),
            'nombresCategorias'  => $nombresCategorias,
            'porHora'            => self::porHora($acreditados),
            'recientes'          => self::recientes($acreditados),
            // Listado COMPLETO de acreditados para el CSV (no limitado a los
            // 20 de "recientes"), con hora, quién acreditó (admin_audit_logs)
            // y taller/sesión inscrito.
            'acreditadosDetalle' => self::acreditadosDetalle($acreditados, $evento->id, $nombresCategorias),
        ];
    }

    private static function totales(Collection $pagados, Collection $acreditados, int $total): array
    {
        return [
            // Inscritos del evento (todos los estados de pago) — contexto.
            'total'       => $total,
            // Acreditables: solo `pago_status=paid`.
            'pagados'     => $pagados->count(),
            'acreditados' => $acreditados->count(),
            'pendientes'  => $pagados->count() - $acreditados->count(),
            // El % de avance se calcula SOLO sobre los pagados (los únicos
            // que el gate de CheckinParticipanteAction dejaría acreditar).
            'porcentaje'  => $pagados->count() > 0
                ? round($acreditados->count() * 100 / $pagados->count(), 1)
                : 0.0,
        ];
    }

    /**
     * Mismo criterio que DashboardInscripcionesData: se agrupa por el id de
     * categoría (campo `participantes.categoria`, que es VARCHAR y puede
     * traer también texto libre de registros viejos/legado) y el nombre se
     * resuelve en la vista vía nombresCategorias.
     */
    private static function porCategoria(Collection $pagados, Collection $acreditados): array
    {
        $acreditadosPorCategoria = $acreditados->countBy(self::claveCategoria(...));

        $pagadosPorCategoria = $pagados->countBy(self::claveCategoria(...));

        $filas = [];
        foreach ($pagadosPorCategoria as $categoria => $totalPagados) {
            $acreditadosEnCategoria = $acreditadosPorCategoria[$categoria] ?? 0;

            $filas[$categoria] = [
                'pagados'     => $totalPagados,
                'acreditados' => $acreditadosEnCategoria,
                'pendientes'  => $totalPagados - $acreditadosEnCategoria,
                'porcentaje'  => $totalPagados > 0
                    ? round($acreditadosEnCategoria * 100 / $totalPagados, 1)
                    : 0.0,
            ];
        }
        ksort($filas);

        return $filas;
    }

    private static function claveCategoria(Participante $p): string
    {
        return (string) ($p->categoria ?: 'sin-categoria');
    }

    /**
     * Ritmo de acreditaciones por hora (agrupado por hora calendario,
     * más reciente primero) — pensado para el día del evento: muestra el
     * flujo en la puerta sin tener que scrollear la lista completa.
     */
    private static function porHora(Collection $acreditados): array
    {
        return $acreditados
            ->countBy(fn (Participante $p) => $p->checked_in_at->format('Y-m-d H:00'))
            ->sortKeysDesc()
            ->map(fn (int $cantidad, string $hora) => ['hora' => $hora, 'cantidad' => $cantidad])
            ->values()
            ->all();
    }

    /** Últimos acreditados (por fecha de check-in, descendente). */
    private static function recientes(Collection $acreditados, int $limite = 20): array
    {
        return $acreditados
            ->sortByDesc(fn (Participante $p) => $p->checked_in_at->getTimestamp())
            ->take($limite)
            ->map(fn (Participante $p) => [
                'participanteId' => $p->id,
                'nombre'         => trim($p->nombre . ' ' . $p->apellido),
                'categoria'      => $p->categoria,
                'referencia'     => $p->registration->referencia,
                'checkedInAt'    => $p->checked_in_at->toIso8601String(),
            ])
            ->values()
            ->all();
    }

    /**
     * Listado COMPLETO de acreditados para el CSV (13/11/2026, pedido del
     * usuario): hora de acreditación, quién acreditó (resuelto desde
     * `admin_audit_logs` — la acción `checkin` la registra
     * CheckinParticipanteAction con el AdminUser del panel o la Persona de
     * la app de staff offline), y el título del taller/sesión inscrito.
     */
    private static function acreditadosDetalle(Collection $acreditados, int $eventoId, Collection $nombresCategorias): array
    {
        // Una entrada por participante (el check-in es idempotente, solo se
        // audita el primer check-in real) — por eso un keyBy alcanza.
        $logs = AdminAuditLog::query()
            ->where('accion', 'checkin')
            ->where('entidad', 'participante')
            ->where('evento_id', $eventoId)
            ->whereIn('entidad_id', $acreditados->pluck('id')->all())
            ->with(['adminUser', 'personaAutor'])
            ->orderByDesc('created_at')
            ->get()
            ->keyBy('entidad_id');

        return $acreditados
            ->sortByDesc(fn (Participante $p) => $p->checked_in_at->getTimestamp())
            ->map(fn (Participante $p) => [
                'participanteId' => $p->id,
                'nombre'         => $p->nombre,
                'apellido'       => $p->apellido,
                'alias'          => $p->alias,
                'categoria'      => $nombresCategorias[$p->categoria] ?? $p->categoria,
                'referencia'     => $p->registration->referencia,
                'checkedInAt'    => $p->checked_in_at->toIso8601String(),
                'acreditadoPor'  => self::nombreAcreditador($logs->get($p->id)),
                'inscripciones'  => self::titulosInscripcion($p),
            ])
            ->values()
            ->all();
    }

    /** Nombre del actor del check-in: AdminUser (panel) o Persona (app staff). */
    private static function nombreAcreditador(?AdminAuditLog $log): string
    {
        if (!$log) {
            return '';
        }

        if ($log->adminUser) {
            return trim((string) $log->adminUser->nombre);
        }

        if ($log->personaAutor) {
            return trim($log->personaAutor->nombre . ' ' . $log->personaAutor->apellido);
        }

        return '';
    }

    /**
     * Título del taller o sesión de congreso que el participante tenía
     * inscrito (participante_taller_sesion) — si es una sesión, su
     * `titulo`; si es un taller sin sesión, su `nombre`. Sin talleres →
     * cadena vacía.
     */
    private static function titulosInscripcion(Participante $p): string
    {
        return $p->talleresSesiones
            ->map(fn (ParticipanteTallerSesion $ts) => $ts->sesionCongreso?->titulo ?: $ts->taller?->nombre)
            ->filter()
            ->unique()
            ->implode('; ');
    }
}
