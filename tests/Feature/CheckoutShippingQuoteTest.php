<?php

namespace Tests\Feature;

use App\Models\Address;
use App\Models\Cart;
use App\Models\CartItem;
use App\Models\Coupon;
use App\Models\Order;
use App\Models\Product;
use App\Models\User;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\Support\FakePaymentProvider;
use Tests\TestCase;

/**
 * Fase 1: el costo de envío del checkout sale únicamente de la cotización
 * del carrier activo (shipping_default_provider) para la dirección elegida.
 */
class CheckoutShippingQuoteTest extends TestCase
{
    use WithRoles;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedRoles();

        config()->set('payments.default', 'fake');
        config()->set('payments.class_map.fake', FakePaymentProvider::class);
    }

    private function clienteConCarrito(): User
    {
        $cliente = $this->clientUser();

        $producto = Product::create([
            'name' => 'Audífonos Pro',
            'sku' => 'SKU-AUD-' . Str::random(6),
            'price' => 150000,
            'stock' => 10,
            'weight' => 0.8,
        ]);

        $cart = Cart::create(['user_id' => $cliente->id]);
        CartItem::create([
            'cart_id' => $cart->id,
            'product_id' => $producto->id,
            'quantity' => 2,
        ]);

        return $cliente;
    }

    private function direccionDe(User $cliente): Address
    {
        return Address::create([
            'user_id' => $cliente->id,
            'ciudad' => 'Bogotá',
            'direccion' => 'Cra 7 # 45-12',
            'codigo_postal' => '110111',
            'es_principal' => true,
        ]);
    }

    /**
     * (10000 + 1.6 kg × 3000) × zona local × servientrega = 14800.
     */
    private function costoEsperadoSimulado(): float
    {
        return (config('shipping.base_cost') + 1.6 * config('shipping.cost_per_kg'))
            * config('shipping.zones.local.multiplier')
            * config('shipping.rate_multipliers.servientrega');
    }

    public function test_preview_sin_direccion_no_cotiza(): void
    {
        $this->actingAs($this->clienteConCarrito(), 'sanctum');

        $data = $this->postJson('/api/v1/checkout/preview', [])
            ->assertStatus(200)
            ->json('data');

        $this->assertEquals(0, $data['shipping']);
        $this->assertNull($data['shipping_quote']);

        Http::assertNothingSent();
    }

    public function test_preview_con_direccion_cotiza_con_el_carrier_activo(): void
    {
        $cliente = $this->clienteConCarrito();
        $direccion = $this->direccionDe($cliente);
        $this->actingAs($cliente, 'sanctum');

        $respuesta = $this->postJson('/api/v1/checkout/preview', [
            'address_id' => $direccion->id,
        ])->assertStatus(200);

        $this->assertEqualsWithDelta($this->costoEsperadoSimulado(), $respuesta->json('data.shipping'), 0.01);
        $this->assertSame('servientrega', $respuesta->json('data.shipping_quote.carrier'));
        $this->assertSame('simulado', $respuesta->json('data.shipping_quote.breakdown.source'));
        $this->assertEquals(2, $respuesta->json('data.shipping_quote.estimated_days'));

        Http::assertNothingSent();
    }

    public function test_si_la_api_del_carrier_activo_falla_hace_fallback_simulado(): void
    {
        config()->set('shipping.default', 'dhl');
        config()->set('shipping.providers.dhl', [
            'api_key' => 'DHL_KEY_TEST',
            'api_secret' => 'DHL_SECRET_TEST',
            'account' => '740980114',
            'base_url' => 'https://express.api.dhl.com/mydhlapi',
            'origen_pais' => 'CO',
            'origen_codigo_postal' => '110111',
            'origen_ciudad' => 'Bogotá',
            'origen_direccion' => 'Carrera 1 # 2-34',
            'origen_nombre' => 'Mi Tienda',
            'origen_telefono' => '+573001234567',
        ]);

        Http::fake(['*' => Http::response('boom', 500)]);

        $cliente = $this->clienteConCarrito();
        $direccion = $this->direccionDe($cliente);
        $this->actingAs($cliente, 'sanctum');

        $respuesta = $this->postJson('/api/v1/checkout/preview', [
            'address_id' => $direccion->id,
        ])->assertStatus(200);

        $this->assertSame('dhl', $respuesta->json('data.shipping_quote.carrier'));
        $this->assertSame('simulado', $respuesta->json('data.shipping_quote.breakdown.source'));
        $this->assertNotEmpty($respuesta->json('data.shipping_quote.breakdown.motivo_fallback'));
        $this->assertGreaterThan(0, $respuesta->json('data.shipping'));

        Http::assertSent(fn ($request) => str_contains($request->url(), '/rates'));
    }

    public function test_pedido_sin_metodo_de_envio_guarda_el_costo_cotizado(): void
    {
        $cliente = $this->clienteConCarrito();
        $direccion = $this->direccionDe($cliente);
        $this->actingAs($cliente, 'sanctum');

        $preview = $this->postJson('/api/v1/checkout/preview', [
            'address_id' => $direccion->id,
        ])->assertStatus(200)->json('data');

        $pedido = $this->postJson('/api/v1/pedidos', [
            'address_id' => $direccion->id,
        ])->assertStatus(201)->json('data');

        $this->assertEqualsWithDelta($preview['shipping'], (float) $pedido['shipping_cost'], 0.01);
        $this->assertEqualsWithDelta($this->costoEsperadoSimulado(), (float) $pedido['shipping_cost'], 0.01);
        $this->assertDatabaseHas('orders', [
            'id' => $pedido['id'],
            'shipping_method_id' => null,
        ]);
    }

    public function test_cupon_free_shipping_anula_la_cotizacion(): void
    {
        Coupon::create([
            'code' => 'ENVIOGRATIS',
            'type' => 'free_shipping',
            'value' => 0,
            'active' => true,
        ]);

        $cliente = $this->clienteConCarrito();
        $direccion = $this->direccionDe($cliente);
        $this->actingAs($cliente, 'sanctum');

        $respuesta = $this->postJson('/api/v1/checkout/preview', [
            'address_id' => $direccion->id,
            'coupon_code' => 'ENVIOGRATIS',
        ])->assertStatus(200);

        $this->assertEquals(0, $respuesta->json('data.shipping'));
        $this->assertNotNull($respuesta->json('data.shipping_quote'));
        $this->assertEqualsWithDelta(
            $this->costoEsperadoSimulado(),
            (float) $respuesta->json('data.discount'),
            0.01
        );
    }

    public function test_pago_aprobado_crea_guia_sin_metodo_de_envio(): void
    {
        $cliente = $this->clientUser();
        $direccion = $this->direccionDe($cliente);

        $order = Order::create([
            'numero' => 'ORD-' . Str::random(6),
            'user_id' => $cliente->id,
            'address_id' => $direccion->id,
            'subtotal' => 150000,
            'total' => 178500,
            'currency' => 'COP',
            'status' => 'nuevo',
            'payment_status' => 'pendiente',
        ]);

        $this->actingAs($cliente, 'sanctum');

        $this->postJson("/api/v1/pedidos/{$order->id}/pagar", [
            'provider' => 'fake',
        ])->assertStatus(200);

        $this->assertDatabaseHas('shipments', [
            'order_id' => $order->id,
            'carrier' => 'servientrega',
            'status' => 'en_preparacion',
        ]);

        $shipment = $order->shipment()->first();
        $this->assertNotNull($shipment);
        $this->assertNotNull($shipment->tracking_number);
        $this->assertStringStartsWith('SERV', $shipment->tracking_number);
        $this->assertDatabaseHas('orders', [
            'id' => $order->id,
            'shipping_method_id' => null,
        ]);
    }
}
