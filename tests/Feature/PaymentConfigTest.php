<?php

namespace Tests\Feature;

use App\Models\Setting;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Configuración de proveedores de pago en /admin/pagos (GET/PUT/probar).
 */
class PaymentConfigTest extends TestCase
{
    use WithRoles;

    public function test_admin_puede_leer_configuracion_de_pagos(): void
    {
        $this->actingAs($this->adminUser(), 'sanctum');

        $response = $this->getJson('/api/v1/admin/configuracion/pagos')
            ->assertStatus(200)
            ->assertJsonPath('success', true);

        $providers = $response->json('data.providers');

        $this->assertIsArray($providers);
        $this->assertNotEmpty($providers);
        $this->assertArrayHasKey('default_provider', $response->json('data'));

        foreach (array_keys(config('payments.class_map')) as $proveedor) {
            $this->assertArrayHasKey($proveedor, $providers, "Falta el proveedor {$proveedor}");
            $this->assertNotEmpty($providers[$proveedor]['required_fields'], "required_fields vacío en {$proveedor}");
            $this->assertArrayHasKey('configured', $providers[$proveedor]);
            $this->assertArrayHasKey('is_default', $providers[$proveedor]);
            $this->assertArrayHasKey('credentials_status', $providers[$proveedor]);
        }
    }

    public function test_guarda_credenciales_cifradas_y_activa_proveedor(): void
    {
        $this->actingAs($this->adminUser(), 'sanctum');

        $this->putJson('/api/v1/admin/configuracion/pagos', [
            'default_provider' => 'payu',
            'credentials' => [
                'payu' => ['api_key' => 'PAYU_SECRET_KEY_123', 'merchant_id' => 'M-99'],
            ],
        ])->assertStatus(200);

        $this->assertSame('payu', config('payments.default'));
        $this->assertSame('payu', Setting::obtener('payment_default_provider'));

        $raw = Setting::where('key', 'payment_payu_credentials')->value('value');
        $this->assertStringNotContainsString('PAYU_SECRET_KEY_123', (string) $raw);

        $this->assertSame('PAYU_SECRET_KEY_123', config('payments.providers.payu.api_key'));

        $this->getJson('/api/v1/admin/configuracion/pagos')
            ->assertStatus(200)
            ->assertJsonPath('data.providers.payu.configured', true)
            ->assertJsonPath('data.providers.payu.is_default', true);
    }

    public function test_rechaza_proveedor_inexistente(): void
    {
        $this->actingAs($this->adminUser(), 'sanctum');

        $this->putJson('/api/v1/admin/configuracion/pagos', [
            'default_provider' => 'inexistente',
        ])->assertStatus(422);

        $this->postJson('/api/v1/admin/configuracion/pagos/probar', [
            'provider' => 'inexistente',
        ])->assertStatus(422);
    }

    public function test_prueba_conexion_mercadopago_exitosa(): void
    {
        $this->actingAs($this->adminUser(), 'sanctum');

        config()->set('payments.providers.mercadopago.access_token', 'MP_TEST_TOKEN');

        Http::fake([
            'api.mercadopago.com/*' => Http::response([
                ['id' => 'visa'],
                ['id' => 'master'],
            ]),
        ]);

        $this->postJson('/api/v1/admin/configuracion/pagos/probar', [
            'provider' => 'mercadopago',
        ])->assertStatus(200)
            ->assertJsonPath('data.success', true);

        Http::assertSent(fn ($request) => str_contains($request->url(), 'payment_methods'));
    }

    public function test_prueba_conexion_falla_devuelve_422(): void
    {
        $this->actingAs($this->adminUser(), 'sanctum');

        config()->set('payments.providers.mercadopago.access_token', 'MP_TEST_TOKEN');

        Http::fake(['*' => Http::response(['message' => 'Invalid access token'], 401)]);

        $this->postJson('/api/v1/admin/configuracion/pagos/probar', [
            'provider' => 'mercadopago',
        ])->assertStatus(422)
            ->assertJson(['type' => 'CONNECTION_FAILED']);
    }

    public function test_prueba_conexion_sin_credenciales(): void
    {
        $this->actingAs($this->adminUser(), 'sanctum');

        config()->set('payments.providers.mercadopago.access_token', null);
        Http::fake();

        $this->postJson('/api/v1/admin/configuracion/pagos/probar', [
            'provider' => 'mercadopago',
        ])->assertStatus(422)
            ->assertJson(['type' => 'CONNECTION_FAILED']);

        Http::assertNothingSent();
    }

    public function test_vendedor_sin_permiso_sobre_configuracion_de_pagos(): void
    {
        $this->actingAs($this->vendedorUser(), 'sanctum');

        $this->getJson('/api/v1/admin/configuracion/pagos')->assertStatus(403);
        $this->putJson('/api/v1/admin/configuracion/pagos', [])->assertStatus(403);
        $this->postJson('/api/v1/admin/configuracion/pagos/probar', ['provider' => 'stripe'])->assertStatus(403);
    }
}
