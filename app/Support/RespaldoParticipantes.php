<?php

namespace App\Support;

use App\Models\Registration;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/**
 * Pagos tardíos (27/12/2026) — ver
 * brain/api_rest_event/PLAN-PAGOS-TARDIOS-19122026.md §1.
 *
 * Copia y restaura los participantes que PurgarDatosPersonaCanceladaAction
 * borra al cancelar una inscripción, para que un pago que llega tarde
 * (caso Navirun 2026) vuelva a tener su corredor.
 *
 * La copia guarda las filas crudas de `participantes` y de todas las tablas
 * que se borran en cascada con él, más los ids de `promo_code_usages`, que
 * al borrar quedan con `participante_id` en null. Restaurar vuelve a
 * insertar todo con los mismos ids, en una transacción: si falta algo que
 * la inscripción usaba (un souvenir, taller, sesión o equipo borrado
 * después), no se restaura nada y se informa el motivo.
 *
 * La copia nunca sale en la API (`$hidden` en Registration).
 */
class RespaldoParticipantes
{
    /** Tablas con FK `participante_id` ON DELETE CASCADE, en orden de inserción. */
    public const TABLAS_HIJAS = [
        'contacto_emergencia_participantes',
        'souvenir_participantes',
        'participante_taller_sesion',
        'answers',
        'sesion_congreso_staff',
        'asistencia_sesion',
        'certificados_congreso_enviados',
        'leads_capturados',
    ];

    public const VERSION = 1;

    /**
     * Guarda la copia de estos participantes de la inscripción. Llamar dentro
     * de la misma transacción que los borra: si esto falla, no se borra nada.
     *
     * @param  list<int>  $participanteIds
     */
    public function guardar(Registration $registration, array $participanteIds): void
    {
        if ($participanteIds === []) {
            return;
        }

        $copia = [
            'version' => self::VERSION,
            'participantes' => $this->filas('participantes', 'id', $participanteIds),
            'hijas' => [],
            'promo_code_usages' => DB::table('promo_code_usages')
                ->whereIn('participante_id', $participanteIds)
                ->pluck('participante_id', 'id')
                ->map(fn ($id) => (int) $id)
                ->all(),
        ];

        foreach (self::TABLAS_HIJAS as $tabla) {
            $copia['hijas'][$tabla] = $this->filas($tabla, 'participante_id', $participanteIds);
        }

        // Una inscripción se cancela una sola vez, pero si ya tenía una copia
        // (p. ej. un retroactivo corrido dos veces) se suma, no se pisa.
        $anterior = $registration->participantes_respaldo;
        if (is_array($anterior) && !empty($anterior['participantes'])) {
            $copia['participantes'] = array_merge($anterior['participantes'], $copia['participantes']);
            foreach (self::TABLAS_HIJAS as $tabla) {
                $copia['hijas'][$tabla] = array_merge($anterior['hijas'][$tabla] ?? [], $copia['hijas'][$tabla]);
            }
            $copia['promo_code_usages'] = ($anterior['promo_code_usages'] ?? []) + $copia['promo_code_usages'];
        }

        $registration->forceFill([
            'participantes_respaldo' => $copia,
            'participantes_respaldo_at' => now(),
        ])->save();
    }

    public function tieneCopia(Registration $registration): bool
    {
        $copia = $registration->participantes_respaldo;

        return is_array($copia) && !empty($copia['participantes']);
    }

    /**
     * Vuelve a insertar los participantes de la copia. Al terminar vacía la
     * copia (los datos ya están de nuevo en su tabla).
     *
     * @return array{restaurados: int, motivo: string|null}
     */
    public function restaurar(Registration $registration): array
    {
        if (!$this->tieneCopia($registration)) {
            return ['restaurados' => 0, 'motivo' => 'La inscripción no tiene copia de sus participantes.'];
        }

        $copia = $registration->participantes_respaldo;

        try {
            DB::transaction(function () use ($registration, $copia) {
                DB::table('participantes')->insert($copia['participantes']);

                foreach (self::TABLAS_HIJAS as $tabla) {
                    foreach (array_chunk($copia['hijas'][$tabla] ?? [], 200) as $filas) {
                        DB::table($tabla)->insert($filas);
                    }
                }

                foreach ($copia['promo_code_usages'] ?? [] as $usageId => $participanteId) {
                    DB::table('promo_code_usages')
                        ->where('id', $usageId)
                        ->where('registration_id', $registration->id)
                        ->whereNull('participante_id')
                        ->update(['participante_id' => $participanteId]);
                }

                $registration->forceFill(['participantes_respaldo' => null])->save();
            });
        } catch (QueryException $e) {
            return ['restaurados' => 0, 'motivo' => $this->motivo($e)];
        }

        return ['restaurados' => count($copia['participantes']), 'motivo' => null];
    }

    /**
     * Documento y correo de los participantes de la copia (para el borrado
     * diferido de Persona).
     *
     * @return list<array{documento: string|null, correo: string|null}>
     */
    public function identidades(Registration $registration): array
    {
        $copia = $registration->participantes_respaldo;

        return array_values(array_map(fn (array $fila): array => [
            'documento' => $fila['numero_documento'] ?? null,
            'correo' => $fila['correo'] ?? null,
        ], is_array($copia) ? ($copia['participantes'] ?? []) : []));
    }

    /**
     * @param  list<int>  $ids
     * @return list<array<string, mixed>>
     */
    private function filas(string $tabla, string $columna, array $ids): array
    {
        return DB::table($tabla)->whereIn($columna, $ids)->orderBy('id')->get()
            ->map(fn ($fila): array => (array) $fila)
            ->values()
            ->all();
    }

    private function motivo(QueryException $e): string
    {
        $mensaje = $e->getMessage();

        // 1452: la fila hija apunta a algo que ya no existe.
        if (($e->errorInfo[1] ?? null) === 1452 && preg_match('/REFERENCES `([a-z_]+)`/', $mensaje, $m)) {
            return "No se pudo restaurar: falta un dato que la inscripción usaba ({$m[1]}).";
        }

        // 1062: el participante (o una fila hija) ya existe con ese id o ese valor único.
        if (($e->errorInfo[1] ?? null) === 1062) {
            return 'No se pudo restaurar: ya existe un dato igual (participante repetido o número de corredor ocupado).';
        }

        return 'No se pudo restaurar: ' . mb_substr($mensaje, 0, 200);
    }
}
