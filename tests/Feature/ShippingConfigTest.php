<?php

namespace Tests\Feature;

use App\Models\Address;
use App\Models\Order;
use App\Models\Setting;
use App\Models\User;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Configuración de proveedores de envío en /admin/envios (GET/PUT/probar).
 */
class ShippingConfigTest extends TestCase
{
    use WithRoles;

    /**
     * @return array<string, string>
     */
    private function credencialesDhl(): array
    {
        return [
            'api_key' => 'DHL_KEY_AKIATEST123',
            'api_secret' => 'DHL_SECRET_S3CR3T',
            'account' => '740980114',
            'origen_pais' => 'CO',
            'origen_codigo_postal' => '110111',
            'origen_ciudad' => 'Bogotá',
            'origen_direccion' => 'Carrera 1 # 2-34',
            'origen_nombre' => 'Mi Tienda',
            'origen_telefono' => '+573001234567',
        ];
    }

    public function test_admin_puede_leer_configuracion_de_envios(): void
    {
        $this->actingAs($this->adminUser(), 'sanctum');

        $response = $this->getJson('/api/v1/admin/configuracion/envios')
            ->assertStatus(200)
            ->assertJsonPath('success', true);

        $data = $response->json('data');
        $providers = $data['providers'];

        $this->assertSame(array_keys(config('shipping.class_map')), array_keys($providers));
        $this->assertSame(config('shipping.default'), $data['default_provider']);

        foreach ($providers as $proveedor => $info) {
            $this->assertNotEmpty($info['required_fields'], "required_fields vacío en {$proveedor}");
            $this->assertArrayHasKey('configured', $info);
            $this->assertArrayHasKey('is_default', $info);
            $this->assertArrayHasKey('credentials_status', $info);
        }

        $this->assertContains('api_key', $providers['dhl']['required_fields']);
        $this->assertContains('username', $providers['servientrega']['required_fields']);
        $this->assertContains('usuario', $providers['interrapidisimo']['required_fields']);
    }

    public function test_guarda_credenciales_cifradas_y_cambia_carrier_activo(): void
    {
        $this->actingAs($this->adminUser(), 'sanctum');

        $this->putJson('/api/v1/admin/configuracion/envios', [
            'default_provider' => 'dhl',
            'credentials' => ['dhl' => $this->credencialesDhl()],
        ])->assertStatus(200);

        $this->assertSame('dhl', config('shipping.default'));
        $this->assertSame('dhl', Setting::obtener('shipping_default_provider'));

        $raw = Setting::where('key', 'shipping_dhl_credentials')->value('value');
        $this->assertStringNotContainsString('DHL_KEY_AKIATEST123', (string) $raw);
        $this->assertStringNotContainsString('DHL_SECRET_S3CR3T', (string) $raw);

        $this->assertSame('DHL_KEY_AKIATEST123', config('shipping.providers.dhl.api_key'));

        $this->getJson('/api/v1/admin/configuracion/envios')
            ->assertStatus(200)
            ->assertJsonPath('data.default_provider', 'dhl')
            ->assertJsonPath('data.providers.dhl.configured', true)
            ->assertJsonPath('data.providers.dhl.is_default', true)
            ->assertJsonPath('data.providers.dhl.credentials_status.api_key', true);
    }

    public function test_rechaza_transportista_inexistente(): void
    {
        $this->actingAs($this->adminUser(), 'sanctum');

        $this->putJson('/api/v1/admin/configuracion/envios', [
            'default_provider' => 'ups',
        ])->assertStatus(422);

        $this->postJson('/api/v1/admin/configuracion/envios/probar', [
            'provider' => 'ups',
        ])->assertStatus(422);
    }

    public function test_prueba_conexion_dhl_contra_su_api(): void
    {
        $this->actingAs($this->adminUser(), 'sanctum');

        config()->set('shipping.providers.dhl', $this->credencialesDhl());

        Http::fake([
            '*/rates' => Http::response([
                'products' => [[
                    'productName' => 'Domestic Express',
                    'totalPrice' => [[
                        'currencyType' => 'BILLC',
                        'priceCurrency' => 'COP',
                        'price' => 52000,
                    ]],
                ]],
            ]),
        ]);

        $this->postJson('/api/v1/admin/configuracion/envios/probar', [
            'provider' => 'dhl',
        ])->assertStatus(200)
            ->assertJsonPath('data.success', true);

        Http::assertSent(fn ($request) => str_contains($request->url(), '/rates')
            && $request->hasHeader('Authorization'));
    }

    public function test_prueba_conexion_dhl_fallida_devuelve_422(): void
    {
        $this->actingAs($this->adminUser(), 'sanctum');

        config()->set('shipping.providers.dhl', $this->credencialesDhl());

        Http::fake(['*' => Http::response('Unauthorized', 401)]);

        $this->postJson('/api/v1/admin/configuracion/envios/probar', [
            'provider' => 'dhl',
        ])->assertStatus(422)
            ->assertJson(['type' => 'CONNECTION_FAILED']);
    }

    public function test_prueba_conexion_sin_credenciales_indica_campos_faltantes(): void
    {
        $this->actingAs($this->adminUser(), 'sanctum');

        config()->set('shipping.providers.servientrega', [
            'username' => null,
            'password' => null,
            'base_url' => 'https://mobile.servientrega.com/ApiIngresoCLientes',
            'origen_pais' => 1,
            'origen_ciudad' => null,
            'id_producto' => 1,
        ]);
        Http::fake();

        $this->postJson('/api/v1/admin/configuracion/envios/probar', [
            'provider' => 'servientrega',
        ])->assertStatus(422)
            ->assertJson(['type' => 'CONNECTION_FAILED']);

        Http::assertNothingSent();
    }

    public function test_vendedor_sin_permiso_sobre_configuracion_de_envios(): void
    {
        $this->actingAs($this->vendedorUser(), 'sanctum');

        $this->getJson('/api/v1/admin/configuracion/envios')->assertStatus(403);
        $this->putJson('/api/v1/admin/configuracion/envios', [])->assertStatus(403);
        $this->postJson('/api/v1/admin/configuracion/envios/probar', ['provider' => 'dhl'])->assertStatus(403);
    }

    public function test_crear_envio_sin_carrier_usa_el_activo(): void
    {
        $this->actingAs($this->adminUser(), 'sanctum');
        $cliente = $this->clientUser();

        $direccion = Address::create([
            'user_id' => $cliente->id,
            'ciudad' => 'Medellín',
            'direccion' => 'Cra 45 # 12-34',
            'codigo_postal' => '050001',
        ]);

        $order = Order::create([
            'numero' => 'ORD-' . Str::random(6),
            'user_id' => $cliente->id,
            'address_id' => $direccion->id,
            'subtotal' => 50000,
            'shipping_cost' => 10000,
            'tax' => 9500,
            'total' => 69500,
            'currency' => 'COP',
            'status' => 'pagado',
            'shipping_status' => 'pendiente',
        ]);

        $this->postJson('/api/v1/admin/envios', ['order_id' => $order->id])
            ->assertStatus(201)
            ->assertJsonPath('data.carrier', config('shipping.default'));

        $this->assertDatabaseHas('shipments', [
            'order_id' => $order->id,
            'carrier' => config('shipping.default'),
        ]);
    }
}
