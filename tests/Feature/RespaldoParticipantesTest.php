<?php

namespace Tests\Feature;

use App\Actions\PurgarDatosPersonaCanceladaAction;
use App\Models\ContactoEmergenciaParticipante;
use App\Models\Equipo;
use App\Models\Evento;
use App\Models\FormType;
use App\Models\Participante;
use App\Models\PromoCode;
use App\Models\PromoCodeUsage;
use App\Models\Registration;
use App\Services\RegistrationService;
use App\Support\RespaldoParticipantes;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use RuntimeException;
use Tests\TestCase;

/**
 * Pagos tardíos (27/12/2026) — PLAN-PAGOS-TARDIOS-19122026.md §1. La copia
 * que guarda PurgarDatosPersonaCanceladaAction y su restauración.
 */
class RespaldoParticipantesTest extends TestCase
{
    use RefreshDatabase;

    private Evento $evento;

    protected function setUp(): void
    {
        parent::setUp();
        $this->evento = Evento::factory()->create(['mantener_datos_persona' => false]);
    }

    private function inscripcion(array $participante = []): Registration
    {
        $formType = FormType::factory()->create(['event_id' => $this->evento->id]);
        $registration = Registration::factory()->create([
            'referencia'    => 'LA-' . Str::upper(Str::random(8)),
            'fecha'         => now(),
            'evento_id'     => $this->evento->id,
            'form_types_id' => $formType->id,
            'evento_nombre' => $this->evento->nombre,
            'tipo_pago'     => 'multipago',
            'pago_status'   => 'pending',
        ]);

        Participante::create([
            'registration_id'  => $registration->id,
            'nombre'           => 'Ana',
            'apellido'         => 'Corredora',
            'genero'           => 'Femenino',
            'tipo_documento'   => 'CI',
            'numero_documento' => '7654321',
            'fecha_nacimiento' => '1990-01-01',
            'edad'             => 36,
            'correo'           => 'ana.respaldo@test.net',
            'direccion'        => 'x',
            'ciudad'           => 'x',
            'telefono'         => '70000000',
            'categoria'        => '10K',
            'subtotal'         => 100,
            ...$participante,
        ]);

        return $registration;
    }

    public function test_al_cancelar_guarda_la_copia_y_restaurar_devuelve_todo_con_los_mismos_ids(): void
    {
        $registration = $this->inscripcion();
        $participante = $registration->participants()->first();
        $contacto = ContactoEmergenciaParticipante::create([
            'participante_id' => $participante->id, 'nombre' => 'Mamá', 'celular' => '2', 'relacion' => 'Madre',
        ]);
        $promo = PromoCode::factory()->create(['event_id' => $this->evento->id]);
        $uso = PromoCodeUsage::create([
            'promo_code_id' => $promo->id, 'registration_id' => $registration->id,
            'participante_id' => $participante->id, 'monto_descontado' => 10, 'used_at' => now(),
        ]);

        app(RegistrationService::class)->updatePaymentStatus($registration->referencia, 'cancelled');

        $this->assertDatabaseMissing('participantes', ['id' => $participante->id]);
        $this->assertNull($uso->fresh()->participante_id);

        $resultado = app(RespaldoParticipantes::class)->restaurar($registration->fresh());

        $this->assertSame(['restaurados' => 1, 'motivo' => null], $resultado);
        $this->assertDatabaseHas('participantes', ['id' => $participante->id, 'numero_documento' => '7654321', 'categoria' => '10K']);
        $this->assertDatabaseHas('contacto_emergencia_participantes', ['id' => $contacto->id, 'participante_id' => $participante->id]);
        $this->assertSame($participante->id, (int) $uso->fresh()->participante_id);
        $this->assertNull($registration->fresh()->participantes_respaldo);
    }

    public function test_si_la_copia_falla_no_se_borra_nada(): void
    {
        $registration = $this->inscripcion();
        $participante = $registration->participants()->first();

        $this->mock(RespaldoParticipantes::class)
            ->shouldReceive('guardar')->andThrow(new RuntimeException('sin espacio'));

        try {
            app(PurgarDatosPersonaCanceladaAction::class)->handle($registration);
            $this->fail('Debió fallar.');
        } catch (RuntimeException) {
        }

        $this->assertDatabaseHas('participantes', ['id' => $participante->id]);
    }

    public function test_si_falta_algo_que_usaba_no_restaura_nada_y_dice_por_que(): void
    {
        $equipo = Equipo::create(['event_id' => $this->evento->id, 'nombre' => 'Los Rápidos']);
        $registration = $this->inscripcion(['equipo_id' => $equipo->id]);
        $participante = $registration->participants()->first();
        ContactoEmergenciaParticipante::create([
            'participante_id' => $participante->id, 'nombre' => 'Mamá', 'celular' => '2', 'relacion' => 'Madre',
        ]);

        app(RegistrationService::class)->updatePaymentStatus($registration->referencia, 'cancelled');
        $equipo->delete();

        $resultado = app(RespaldoParticipantes::class)->restaurar($registration->fresh());

        $this->assertSame(0, $resultado['restaurados']);
        $this->assertStringContainsString('equipos', $resultado['motivo']);
        $this->assertDatabaseMissing('participantes', ['id' => $participante->id]);
        $this->assertDatabaseMissing('contacto_emergencia_participantes', ['participante_id' => $participante->id]);
        $this->assertNotNull($registration->fresh()->participantes_respaldo);
    }

    public function test_la_copia_no_sale_en_la_api(): void
    {
        $registration = $this->inscripcion();
        app(RegistrationService::class)->updatePaymentStatus($registration->referencia, 'cancelled');

        $this->assertNotNull($registration->fresh()->participantes_respaldo);
        $json = $this->getJson("/api/v1/registrations/{$registration->referencia}")->assertOk()->getContent();

        $this->assertStringNotContainsString('participantes_respaldo', $json);
        $this->assertStringNotContainsString('7654321', $json);
    }
}
