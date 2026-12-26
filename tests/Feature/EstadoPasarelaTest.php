<?php

namespace Tests\Feature;

use App\Models\Evento;
use App\Models\FormType;
use App\Models\PagoTardio;
use App\Models\Participante;
use App\Models\Registration;
use App\Models\RegistrationNotification;
use App\Services\RegistrationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Pagos tardíos (27/12/2026) — PLAN-PAGOS-TARDIOS-19122026.md §3. Antes de
 * vencer una inscripción se le pregunta a la pasarela a través de `event`
 * (api/interno_estado_pago.php, acá simulado con Http::fake).
 */
class EstadoPasarelaTest extends TestCase
{
    use RefreshDatabase;

    private const URL = 'https://event.test/api/interno_estado_pago.php';

    private FormType $formType;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        config([
            'services.event_internal.url' => self::URL,
            'services.internal.secret' => 'secreto-de-prueba',
        ]);
        $evento = Evento::factory()->create(['mantener_datos_persona' => false]);
        $this->formType = FormType::factory()->create([
            'event_id' => $evento->id, 'tiempo_expiracion_min' => 30, 'cupo_total' => 100,
        ]);
    }

    private function pendiente(int $minutos = 60, string $tipoPago = 'multipago'): Registration
    {
        $registration = Registration::factory()->create([
            'referencia'       => 'LA-' . Str::upper(Str::random(8)),
            'fecha'            => now(),
            'evento_id'        => $this->formType->event_id,
            'form_types_id'    => $this->formType->id,
            'evento_nombre'    => 'x',
            'tipo_pago'        => $tipoPago,
            'pago_status'      => 'pending',
            'pay_order_number' => '196574485',
        ]);
        Participante::create([
            'registration_id' => $registration->id, 'nombre' => 'Ana', 'apellido' => 'Corredora',
            'genero' => 'Femenino', 'tipo_documento' => 'CI', 'numero_documento' => (string) random_int(1000000, 9999999),
            'fecha_nacimiento' => '1990-01-01', 'edad' => 36, 'correo' => Str::random(8) . '@test.net',
            'direccion' => 'x', 'ciudad' => 'x', 'telefono' => '7', 'categoria' => '10K', 'subtotal' => 100,
        ]);
        DB::table('registrations')->where('id', $registration->id)->update(['created_at' => now()->subMinutes($minutos)]);

        return $registration->fresh();
    }

    private function pasarelaResponde(string $estado): void
    {
        Http::fake([self::URL . '*' => Http::response(['estado' => $estado])]);
    }

    public function test_si_la_pasarela_dice_pagado_se_confirma_en_vez_de_cancelar(): void
    {
        $this->pasarelaResponde('pagado');
        $registration = $this->pendiente();

        $this->artisan('notificaciones:expirar-pendientes')->assertSuccessful();

        $this->assertSame('paid', $registration->fresh()->pago_status);
        $this->assertSame(1, $registration->participants()->count());
        Http::assertSent(fn (Request $r) => $r->hasHeader('X-Internal-Secret', 'secreto-de-prueba')
            && $r['referencia'] === $registration->referencia
            && $r['tipo_pago'] === 'multipago'
            && $r['pay_order_number'] === '196574485');
    }

    public function test_si_dice_pendiente_se_cancela_como_siempre(): void
    {
        $this->pasarelaResponde('pendiente');
        $registration = $this->pendiente();

        $this->artisan('notificaciones:expirar-pendientes')->assertSuccessful();

        $this->assertSame('cancelled', $registration->fresh()->pago_status);
    }

    public function test_si_no_se_sabe_espera_y_a_las_24_horas_cancela(): void
    {
        $this->pasarelaResponde('desconocido');
        $reciente = $this->pendiente(60);
        $vieja = $this->pendiente(30 + 24 * 60 + 5);

        $this->artisan('notificaciones:expirar-pendientes')->assertSuccessful();

        $this->assertSame('pending', $reciente->fresh()->pago_status);
        $this->assertSame('cancelled', $vieja->fresh()->pago_status);
    }

    public function test_si_event_no_contesta_espera(): void
    {
        Http::fake([self::URL . '*' => Http::response('Internal error', 500)]);
        $registration = $this->pendiente();

        $this->artisan('notificaciones:expirar-pendientes')->assertSuccessful();

        $this->assertSame('pending', $registration->fresh()->pago_status);
    }

    public function test_tras_tres_fallos_seguidos_deja_de_preguntar_en_la_corrida(): void
    {
        Http::fake([self::URL . '*' => Http::response('caído', 503)]);
        foreach (range(1, 5) as $i) {
            $this->pendiente();
        }

        $this->artisan('notificaciones:expirar-pendientes')->assertSuccessful();

        Http::assertSentCount(3);
        $this->assertSame(5, Registration::where('pago_status', 'pending')->count());
    }

    public function test_sin_url_configurada_se_comporta_como_antes(): void
    {
        config(['services.event_internal.url' => null]);
        Http::fake();
        $registration = $this->pendiente();

        $this->artisan('notificaciones:expirar-pendientes')->assertSuccessful();

        $this->assertSame('cancelled', $registration->fresh()->pago_status);
        Http::assertNothingSent();
    }

    public function test_los_pagos_sin_pasarela_no_se_consultan(): void
    {
        Http::fake();
        $registration = $this->pendiente(60, 'qr');

        $this->artisan('notificaciones:expirar-pendientes')->assertSuccessful();

        $this->assertSame('cancelled', $registration->fresh()->pago_status);
        Http::assertNothingSent();
    }

    public function test_revertir_cupo_tambien_pregunta_antes_de_cancelar(): void
    {
        $this->pasarelaResponde('pagado');
        $pagada = $this->pendiente(60, 'sip');
        RegistrationNotification::create([
            'registration_id' => $pagada->id, 'tipo' => 'recordatorio_15',
            'canal' => 'email', 'enviado_at' => now()->subDays(30),
        ]);

        $this->artisan('notificaciones:revertir-cupo')->assertSuccessful();

        $this->assertSame('paid', $pagada->fresh()->pago_status);
        Http::assertSent(fn (Request $r) => $r['tipo_pago'] === 'sip' && $r['referencia'] === $pagada->referencia);
    }

    public function test_la_conciliacion_recupera_una_cancelada_que_si_se_pago(): void
    {
        $registration = $this->pendiente();
        app(RegistrationService::class)->updatePaymentStatus($registration->referencia, 'cancelled');
        $this->assertSame(0, $registration->participants()->count());
        $this->pasarelaResponde('pagado');

        $this->artisan('pagos:conciliar-canceladas')->assertSuccessful();
        $this->artisan('pagos:conciliar-canceladas')->assertSuccessful();

        $this->assertSame('paid', $registration->fresh()->pago_status);
        $this->assertSame(1, $registration->participants()->count());
        $caso = PagoTardio::where('registration_id', $registration->id)->first();
        $this->assertSame('conciliacion', $caso->origen);
        $this->assertSame(PagoTardio::RECUPERADO, $caso->resultado);
        Http::assertSentCount(1);
    }

    public function test_la_conciliacion_no_toca_las_canceladas_no_pagadas_ni_las_viejas(): void
    {
        $noPagada = $this->pendiente();
        app(RegistrationService::class)->updatePaymentStatus($noPagada->referencia, 'cancelled');
        $vieja = $this->pendiente();
        app(RegistrationService::class)->updatePaymentStatus($vieja->referencia, 'cancelled');
        DB::table('registrations')->where('id', $vieja->id)->update([
            'participantes_respaldo_at' => now()->subDays(8), 'updated_at' => now()->subDays(8),
        ]);
        $this->pasarelaResponde('pendiente');

        $this->artisan('pagos:conciliar-canceladas')->assertSuccessful();

        $this->assertSame('cancelled', $noPagada->fresh()->pago_status);
        $this->assertSame(0, PagoTardio::count());
        Http::assertSentCount(1);
    }
}
