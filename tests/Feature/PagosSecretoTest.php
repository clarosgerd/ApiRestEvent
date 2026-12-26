<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Log;
use Mockery;
use Tests\TestCase;

/**
 * Rutas que confirman pagos (26/12/2026) — RequiresPaymentSecret. Con
 * referencias inexistentes alcanza: si el middleware deja pasar, el
 * controlador responde 404; si corta, 403.
 */
class PagosSecretoTest extends TestCase
{
    use RefreshDatabase;

    private const SECRETO = 'secreto-de-prueba';

    /** @return array<string, array{0: string, 1: array<string, mixed>}> */
    public static function rutas(): array
    {
        return [
            'inscripción' => ['/api/v1/registrations/FAKE-REF/payment', ['pago_status' => 'paid']],
            'saldo'       => ['/api/v1/pagos-saldo/SA-FAKE/confirmar', []],
            'adicional'   => ['/api/v1/pagos-adicionales/AD-FAKE/confirmar', []],
        ];
    }

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.internal.secret' => self::SECRETO]);
    }

    /** @dataProvider rutas */
    public function test_con_el_interruptor_apagado_deja_pasar_y_registra_la_llamada(string $uri, array $body): void
    {
        config(['services.pagos.exigir_secreto' => false]);
        Log::spy();
        Log::shouldReceive('channel')->with('pagos')->andReturnSelf();

        $this->patchJson($uri, $body)->assertNotFound();

        Log::shouldHaveReceived('warning')->with('Confirmación de pago sin secreto válido', Mockery::on(
            fn (array $contexto): bool => $contexto['motivo'] === 'sin secreto' && $contexto['rechazada'] === false,
        ));
    }

    /** @dataProvider rutas */
    public function test_con_el_interruptor_encendido_rechaza_sin_secreto_o_con_otro(string $uri, array $body): void
    {
        config(['services.pagos.exigir_secreto' => true]);

        $this->patchJson($uri, $body)->assertForbidden();
        $this->patchJson($uri, $body, ['X-Internal-Secret' => 'otro'])->assertForbidden();
    }

    /** @dataProvider rutas */
    public function test_con_el_secreto_correcto_pasa_sin_registrar_nada(string $uri, array $body): void
    {
        config(['services.pagos.exigir_secreto' => true]);
        Log::spy();

        $this->patchJson($uri, $body, ['X-Internal-Secret' => self::SECRETO])->assertNotFound();

        Log::shouldNotHaveReceived('warning', ['Confirmación de pago sin secreto válido', Mockery::any()]);
    }

    public function test_sin_secreto_configurado_y_encendido_rechaza_todo(): void
    {
        config(['services.internal.secret' => '', 'services.pagos.exigir_secreto' => true]);

        $this->patchJson('/api/v1/pagos-saldo/SA-FAKE/confirmar', [], ['X-Internal-Secret' => ''])->assertForbidden();
    }
}
