<?php

namespace Tests\Feature;

use App\Models\Address;
use App\Models\Order;
use App\Models\Shipment;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

class TrackingVisibilityTest extends TestCase
{
    use RefreshDatabase;

    private function pedidoConDireccion(User $cliente): Order
    {
        $direccion = Address::create([
            'user_id' => $cliente->id,
            'ciudad' => 'Medellín',
            'direccion' => 'Cra 45 # 12-34',
            'codigo_postal' => '050001',
        ]);

        return Order::create([
            'numero' => 'ORD-' . Str::random(6),
            'user_id' => $cliente->id,
            'address_id' => $direccion->id,
            'subtotal' => 50000,
            'shipping_cost' => 10000,
            'tax' => 9500,
            'total' => 69500,
            'currency' => 'COP',
            'status' => 'pagado',
            'shipping_status' => 'en_transito',
        ]);
    }

    private function cliente(): User
    {
        return User::factory()->create();
    }

    public function test_tracking_publico_incluye_url_y_fuente_local(): void
    {
        Http::fake();

        $order = $this->pedidoConDireccion($this->cliente());
        Shipment::create([
            'order_id' => $order->id,
            'carrier' => 'servientrega',
            'tracking_number' => 'SERV-ABCDEF1234',
            'status' => 'en_transito',
        ]);

        $respuesta = $this->getJson('/api/v1/envios/tracking/SERV-ABCDEF1234')
            ->assertStatus(200);

        $this->assertSame('local', $respuesta->json('data.source'));
        $url = $respuesta->json('data.tracking_url');
        $this->assertIsString($url);
        $this->assertStringContainsString('servientrega.com', $url);
        $this->assertStringContainsString('SERV-ABCDEF1234', $url);
        Http::assertNothingSent();
    }

    public function test_tracking_con_api_usa_fuente_api_y_eventos_remotos(): void
    {
        config()->set('shipping.providers.dhl', [
            'api_key' => 'DHL_KEY_TEST',
            'api_secret' => 'DHL_SECRET_TEST',
            'account' => '740980114',
            'base_url' => 'https://express.api.dhl.com/mydhlapi',
            'product_code' => 'N',
            'origen_pais' => 'CO',
            'origen_codigo_postal' => '110111',
            'origen_ciudad' => 'Bogotá',
            'origen_direccion' => 'Carrera 1 # 2-34',
            'origen_nombre' => 'Mi Tienda',
            'origen_telefono' => '+573001234567',
        ]);

        Http::fake([
            '*/tracking/*' => Http::response([
                'shipments' => [[
                    'status' => 'delivered',
                    'description' => 'Delivered',
                    'events' => [
                        ['date' => '2026-11-05', 'time' => '10:15', 'description' => 'Delivered'],
                        ['date' => '2026-11-03', 'time' => '08:00', 'description' => 'In transit'],
                    ],
                ]],
            ]),
        ]);

        $order = $this->pedidoConDireccion($this->cliente());
        Shipment::create([
            'order_id' => $order->id,
            'carrier' => 'dhl',
            'tracking_number' => 'JD014100001234567890',
            'status' => 'en_transito',
        ]);

        $respuesta = $this->getJson('/api/v1/envios/tracking/JD014100001234567890')
            ->assertStatus(200);

        $this->assertSame('api', $respuesta->json('data.source'));
        $this->assertSame('entregado', $respuesta->json('data.status'));

        $url = $respuesta->json('data.tracking_url');
        $this->assertStringContainsString('dhl.com', $url);
        $this->assertStringContainsString('JD014100001234567890', $url);

        $eventos = $respuesta->json('data.events');
        $this->assertNotEmpty($eventos);
        $descripciones = array_column($eventos, 'description');
        $this->assertContains('Delivered', $descripciones);
        $this->assertContains('In transit', $descripciones);
        $this->assertArrayHasKey('date', $eventos[0]);
    }

    public function test_carrier_desconocido_no_tiene_url(): void
    {
        Http::fake();

        $order = $this->pedidoConDireccion($this->cliente());
        Shipment::create([
            'order_id' => $order->id,
            'carrier' => 'patito_express',
            'tracking_number' => 'PATITO-001',
            'status' => 'en_transito',
        ]);

        $respuesta = $this->getJson('/api/v1/envios/tracking/PATITO-001')
            ->assertStatus(200);

        $this->assertSame('local', $respuesta->json('data.source'));
        $this->assertNull($respuesta->json('data.tracking_url'));
    }
}
