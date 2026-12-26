<?php

namespace Tests\Feature;

use App\Mail\PagoTardioMail;
use App\Models\AdminUser;
use App\Models\CajaTurno;
use App\Models\Evento;
use App\Models\FormType;
use App\Models\PagoTardio;
use App\Models\Participante;
use App\Models\Registration;
use App\Services\RegistrationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Pagos tardíos (27/12/2026) — PLAN-PAGOS-TARDIOS-19122026.md §2.
 * RecuperarPagoTardioAction por sus dos entradas: el pago que llega por la
 * app (webhook) y el barrido de `paid` sin participante (UPDATE externo).
 */
class RecuperarPagoTardioTest extends TestCase
{
    use RefreshDatabase;

    private Evento $evento;
    private FormType $formType;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        config(['services.pagos.aviso_correo' => 'equipo@pagos.test']);
        $this->evento = Evento::factory()->create(['mantener_datos_persona' => false]);
        $this->formType = FormType::factory()->create(['event_id' => $this->evento->id, 'cupo_total' => 100]);
    }

    private function inscripcion(string $documento = '7654321', string $estado = 'pending'): Registration
    {
        $registration = Registration::factory()->create([
            'referencia'       => 'LA-' . Str::upper(Str::random(8)),
            'fecha'            => now(),
            'evento_id'        => $this->evento->id,
            'form_types_id'    => $this->formType->id,
            'evento_nombre'    => $this->evento->nombre,
            'tipo_pago'        => 'multipago',
            'pago_status'      => $estado,
            'pay_order_number' => '196574485',
        ]);

        Participante::create([
            'registration_id'  => $registration->id,
            'nombre'           => 'Ana',
            'apellido'         => 'Corredora',
            'genero'           => 'Femenino',
            'tipo_documento'   => 'CI',
            'numero_documento' => $documento,
            'fecha_nacimiento' => '1990-01-01',
            'edad'             => 36,
            'correo'           => "ana.{$documento}@test.net",
            'direccion'        => 'x',
            'ciudad'           => 'x',
            'telefono'         => '70000000',
            'categoria'        => '10K',
            'subtotal'         => 100,
        ]);

        return $registration;
    }

    /** Vence como lo hace ExpirarInscripcionesPendientesAction: cancela y purga. */
    private function vencer(Registration $registration): void
    {
        app(RegistrationService::class)->updatePaymentStatus($registration->referencia, 'cancelled');
        $this->assertSame(0, $registration->participants()->count());
    }

    private function caso(Registration $registration): ?PagoTardio
    {
        return PagoTardio::where('registration_id', $registration->id)->first();
    }

    public function test_webhook_tardio_con_copia_restaura_al_corredor_y_queda_paid(): void
    {
        $registration = $this->inscripcion();
        $participanteId = $registration->participants()->value('id');
        $this->vencer($registration);

        $resultado = app(RegistrationService::class)->updatePaymentStatus($registration->referencia, 'paid');

        $this->assertSame('paid', $resultado->pago_status);
        $this->assertDatabaseHas('participantes', ['id' => $participanteId, 'registration_id' => $registration->id]);
        $this->assertSame(PagoTardio::RECUPERADO, $this->caso($registration)->resultado);
        $this->assertDatabaseHas('registration_notifications', [
            'registration_id' => $registration->id, 'tipo' => 'pago_confirmado', 'canal' => 'email',
        ]);
        Mail::assertSent(PagoTardioMail::class, fn ($m) => $m->hasTo('equipo@pagos.test'));

        $html = (new PagoTardioMail($this->caso($registration)))->render();
        $this->assertStringContainsString($registration->referencia, $html);
        $this->assertStringContainsString('196574485', $html);
        $this->assertStringNotContainsString('7654321', $html); // sin CI del corredor
    }

    public function test_caso_navirun_update_externo_y_el_barrido_lo_restaura_con_un_solo_comprobante(): void
    {
        $registration = $this->inscripcion();
        $this->vencer($registration);

        // El proceso externo la marca pagada directo en la base.
        DB::table('registrations')->where('id', $registration->id)->update(['pago_status' => 'paid']);

        $this->artisan('pagos:recuperar-sin-participante')->assertSuccessful();
        $this->artisan('pagos:recuperar-sin-participante')->assertSuccessful();

        $this->assertSame(1, $registration->participants()->count());
        $this->assertSame('paid', $registration->fresh()->pago_status);
        $this->assertSame(1, DB::table('registration_notifications')
            ->where('registration_id', $registration->id)->where('tipo', 'pago_confirmado')->where('canal', 'email')->count());
        $this->assertSame(1, PagoTardio::count());
        Mail::assertSent(PagoTardioMail::class, 1 + ($this->evento->organizador?->email ? 1 : 0));
    }

    public function test_sin_copia_no_cambia_el_estado_y_avisa_una_sola_vez(): void
    {
        $registration = $this->inscripcion();
        $registration->participants()->delete();
        $registration->update(['pago_status' => 'cancelled']);

        app(RegistrationService::class)->updatePaymentStatus($registration->referencia, 'paid');
        app(RegistrationService::class)->updatePaymentStatus($registration->referencia, 'paid');

        $this->assertSame('cancelled', $registration->fresh()->pago_status);
        $this->assertSame(PagoTardio::SIN_COPIA, $this->caso($registration)->resultado);
        $this->assertNotNull($this->caso($registration)->avisado_at);
        Mail::assertSent(PagoTardioMail::class, fn ($m) => $m->hasTo('equipo@pagos.test'));
        $this->assertSame(1, collect(Mail::sent(PagoTardioMail::class))->filter(fn ($m) => $m->hasTo('equipo@pagos.test'))->count());
    }

    public function test_anulada_en_caja_nunca_se_revive(): void
    {
        $registration = $this->inscripcion();
        $admin = AdminUser::factory()->create(['rol' => 'cajero', 'evento_id' => $this->evento->id]);
        $turno = CajaTurno::create([
            'evento_id' => $this->evento->id, 'admin_user_id' => $admin->id,
            'fondo_inicial' => 0, 'estado' => 'abierto', 'abierto_at' => now(),
        ]);
        DB::table('caja_movimientos')->insert([
            'caja_turno_id' => $turno->id, 'evento_id' => $this->evento->id, 'registration_id' => $registration->id,
            'admin_user_id' => $admin->id, 'tipo' => 'anulacion', 'monto' => -100, 'metodo_pago' => 'EFECTIVO',
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->vencer($registration);

        app(RegistrationService::class)->updatePaymentStatus($registration->referencia, 'paid');

        $this->assertSame('cancelled', $registration->fresh()->pago_status);
        $this->assertSame(0, $registration->participants()->count());
        $this->assertSame(PagoTardio::ANULADA, $this->caso($registration)->resultado);
    }

    public function test_si_ya_tiene_otra_inscripcion_vigente_no_se_duplica(): void
    {
        $vencida = $this->inscripcion('5551234');
        $this->vencer($vencida);
        $this->inscripcion('5551234', 'paid');

        app(RegistrationService::class)->updatePaymentStatus($vencida->referencia, 'paid');

        $this->assertSame('cancelled', $vencida->fresh()->pago_status);
        $this->assertSame(0, $vencida->participants()->count());
        $caso = $this->caso($vencida);
        $this->assertSame(PagoTardio::DUPLICADO, $caso->resultado);
        $this->assertStringContainsString('pagó dos veces', $caso->detalle);
    }

    public function test_con_el_cupo_lleno_igual_se_acepta_y_lo_indica(): void
    {
        $this->formType->update(['cupo_total' => 1]);
        $vencida = $this->inscripcion('1111111');
        $this->vencer($vencida);
        $this->inscripcion('2222222', 'paid'); // ocupa el único lugar

        app(RegistrationService::class)->updatePaymentStatus($vencida->referencia, 'paid');

        $this->assertSame('paid', $vencida->fresh()->pago_status);
        $caso = $this->caso($vencida);
        $this->assertSame(PagoTardio::RECUPERADO, $caso->resultado);
        $this->assertTrue($caso->sobre_cupo);
        $this->assertStringContainsString('cupo lleno', $caso->detalle);
    }

    public function test_el_barrido_no_toca_las_legadas(): void
    {
        $registration = $this->inscripcion();
        $registration->participants()->delete();
        DB::table('registrations')->where('id', $registration->id)->update(['pago_status' => 'paid', 'origen_legado' => 'etl']);

        $this->artisan('pagos:recuperar-sin-participante')->assertSuccessful();

        $this->assertSame(0, PagoTardio::count());
        Mail::assertNothingSent();
    }
}
