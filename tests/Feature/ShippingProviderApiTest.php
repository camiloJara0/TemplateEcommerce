<?php

namespace Tests\Feature;

use App\Models\Address;
use App\Models\Order;
use App\Models\Shipment;
use App\Services\Shipping\CoordinadoraProvider;
use App\Services\Shipping\DHLProvider;
use App\Services\Shipping\FedExProvider;
use App\Services\Shipping\InterrapidisimoProvider;
use App\Services\Shipping\ServientregaProvider;
use App\Services\Shipping\ShippingException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Integración real de los 5 transportistas (modo híbrido): con credenciales
 * consumen su API (Http::fake), sin credenciales siguen simulados.
 */
class ShippingProviderApiTest extends TestCase
{
    use WithRoles;

    // ── Configuración de prueba ─────────────────────────────────────────────

    private function configurarServientrega(): void
    {
        config()->set('shipping.providers.servientrega', [
            'username' => 'tienda@demo.com',
            'password' => 'secreta123',
            'base_url' => 'https://mobile.servientrega.com/ApiIngresoCLientes',
            'soap_url' => 'http://web.servientrega.com:8081/GeneracionGuias.asmx',
            'origen_pais' => 1,
            'origen_ciudad' => '1101',
            'id_producto' => 1,
        ]);
    }

    private function configurarCoordinadora(): void
    {
        config()->set('shipping.providers.coordinadora', [
            'api_key' => 'APIKEY123',
            'clave' => 'CLAVE456',
            'usuario' => 'demo@tienda.com',
            'nit' => '900123456',
            'div' => '00',
            'cuenta' => '900123456',
            'producto' => 1,
            'nivel_servicio' => 1,
            'origen_ciudad' => '11001000',
            'origen_nombre' => 'Mi Tienda SAS',
            'origen_direccion' => 'Carrera 7 # 40-62',
            'origen_telefono' => '+573001112233',
        ]);
    }

    private function configurarDhl(): void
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
    }

    private function configurarFedex(): void
    {
        config()->set('shipping.providers.fedex', [
            'api_key' => 'FEDEX_KEY_TEST',
            'api_secret' => 'FEDEX_SECRET_TEST',
            'account' => '740980114',
            'base_url' => 'https://apis.fedex.com',
            'service_type' => 'FEDEX_EXPRESS_SAVER',
            'origen_pais' => 'CO',
            'origen_codigo_postal' => '110111',
            'origen_ciudad' => 'Bogotá',
            'origen_direccion' => 'Carrera 1 # 2-34',
            'origen_nombre' => 'Mi Tienda',
            'origen_telefono' => '+573001234567',
        ]);
    }

    private function configurarInter(): void
    {
        config()->set('shipping.providers.interrapidisimo', [
            'usuario' => 'demo',
            'clave' => 'demo123',
            'api_key' => 'INTER_API_KEY',
            'cliente_id' => '12345',
            'base_url' => 'https://www3.interrapidisimo.com',
            'servicio_id' => 1,
            'tipo_entrega' => 1,
            'tipo_envio' => 1,
            'origen_ciudad' => '11001000',
        ]);
    }

    private function envioDePrueba(string $carrier): Shipment
    {
        $cliente = $this->clientUser();

        $direccion = Address::create([
            'user_id' => $cliente->id,
            'pais' => 'Colombia',
            'ciudad' => 'Medellín',
            'direccion' => 'Cra 45 # 12-34',
            'codigo_postal' => '050001',
            'telefono' => '+573007654321',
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

        return Shipment::create([
            'order_id' => $order->id,
            'carrier' => $carrier,
            'status' => 'pendiente',
            'destinatario' => 'Ana Torres Ruiz',
            'direccion' => $direccion->direccion,
            'ciudad' => $direccion->ciudad,
            'codigo_postal' => $direccion->codigo_postal,
            'weight' => 1.5,
            'cost' => 30000,
        ]);
    }

    // ── Híbrido ─────────────────────────────────────────────────────────────

    public function test_sin_credenciales_cotizan_simulado_sin_llamar_las_apis(): void
    {
        Http::fake();

        $esperado = [
            'servientrega' => ServientregaProvider::class,
            'coordinadora' => CoordinadoraProvider::class,
            'dhl' => DHLProvider::class,
            'fedex' => FedExProvider::class,
            'interrapidisimo' => InterrapidisimoProvider::class,
        ];

        foreach ($esperado as $nombre => $clase) {
            $cotizacion = (new $clase())->cotizar([
                'weight' => 2,
                'ciudad' => 'Medellín',
                'pais' => 'Colombia',
                'codigo_postal' => '050011',
            ]);

            $this->assertSame($nombre, $cotizacion['carrier']);
            $this->assertGreaterThan(0, $cotizacion['cost']);
            $this->assertNotSame('api', $cotizacion['breakdown']['source'] ?? null);
        }

        Http::assertNothingSent();
    }

    // ── Servientrega ────────────────────────────────────────────────────────

    public function test_servientrega_cotiza_contra_su_api_rest(): void
    {
        $this->configurarServientrega();

        Http::fake([
            '*/CiudadesOrigen*' => Http::response([
                ['Id' => 531, 'Nombre' => 'BOGOTA'],
                ['Id' => 5001, 'Nombre' => 'MEDELLIN'],
            ]),
            '*/Tarifas*' => Http::response([
                'Code' => 1,
                'Message' => 'OK',
                'Results' => [[[
                    'tarifa' => 45500,
                    'diasComerciales' => 2,
                    'nombreTiempoEntrega' => 'Estándar',
                ]]],
            ]),
        ]);

        $cotizacion = (new ServientregaProvider())->cotizar([
            'weight' => 2,
            'ciudad' => 'Bogotá',
            'pais' => 'Colombia',
            'valor_declarado' => 80000,
        ]);

        $this->assertEquals(45500, $cotizacion['cost']);
        $this->assertEquals(2, $cotizacion['estimated_days']);
        $this->assertSame('api', $cotizacion['breakdown']['source']);

        Http::assertSent(fn ($request) => str_contains($request->url(), '/api/Cotizador/Tarifas/1101/531/'));
    }

    public function test_servientrega_error_de_api_lanza_shipping_exception(): void
    {
        $this->configurarServientrega();

        Http::fake([
            '*/Tarifas*' => Http::response(['Code' => 97, 'Message' => 'Ciudad origen no válida']),
        ]);

        $this->expectException(ShippingException::class);
        $this->expectExceptionMessage('Ciudad origen no válida');

        (new ServientregaProvider())->cotizar(['weight' => 2, 'ciudad' => '531', 'pais' => 'Colombia']);
    }

    public function test_servientrega_crea_guia_por_soap(): void
    {
        $this->configurarServientrega();

        Http::fake([
            '*GeneracionGuias*' => Http::response(<<<'XML'
<?xml version="1.0" encoding="utf-8"?>
<soap:Envelope xmlns:soap="http://schemas.xmlsoap.org/soap/envelope/">
  <soap:Body>
    <CrearEnvioExternoResponse xmlns="http://tempuri.org/">
      <CrearEnvioExternoResult>true</CrearEnvioExternoResult>
      <arrayGuias xmlns:a="http://schemas.datacontract.org/2004/07/"><a:string>9876543210</a:string></arrayGuias>
    </CrearEnvioExternoResponse>
  </soap:Body>
</soap:Envelope>
XML),
        ]);

        $shipment = $this->envioDePrueba('servientrega');
        $resultado = (new ServientregaProvider())->crearEnvio($shipment);

        $this->assertSame('9876543210', $resultado['tracking_number']);
        $this->assertSame('9876543210', $shipment->fresh()->tracking_number);

        Http::assertSent(fn ($request) => str_contains($request->body(), 'CrearEnvioExterno')
            && str_contains($request->body(), 'AuthHeader')
            && str_contains($request->body(), '<Num_PesoTotal>1.5</Num_PesoTotal>'));
    }

    public function test_servientrega_test_connection(): void
    {
        $this->configurarServientrega();

        Http::fake([
            '*/Tarifas*' => Http::response([
                'Code' => 1,
                'Message' => 'OK',
                'Results' => [[['tarifa' => 38000]]],
            ]),
        ]);

        $resultado = (new ServientregaProvider())->testConnection();

        $this->assertTrue($resultado['success']);
        $this->assertStringContainsString('exitosa', $resultado['message']);
    }

    // ── Coordinadora ────────────────────────────────────────────────────────

    public function test_coordinadora_cotiza_por_soap(): void
    {
        $this->configurarCoordinadora();

        Http::fake([
            '*ags/1.4*' => Http::response(<<<'XML'
<?xml version="1.0" encoding="utf-8"?>
<soap:Envelope xmlns:soap="http://schemas.xmlsoap.org/soap/envelope/">
  <soap:Body>
    <Cotizador_cotizarResponse xmlns="https://sandbox.coordinadora.com/ags/1.4/server.php">
      <Cotizador_cotizarResult>
        <flete_total>33000</flete_total>
        <flete_fijo>8000</flete_fijo>
        <flete_variable>25000</flete_variable>
        <dias_entrega>2</dias_entrega>
      </Cotizador_cotizarResult>
    </Cotizador_cotizarResponse>
  </soap:Body>
</soap:Envelope>
XML),
        ]);

        $cotizacion = (new CoordinadoraProvider())->cotizar([
            'weight' => 1.2,
            'ciudad' => 'Medellín',
            'pais' => 'Colombia',
            'valor_declarado' => 100000,
        ]);

        $this->assertEquals(33000, $cotizacion['cost']);
        $this->assertEquals(2, $cotizacion['estimated_days']);

        Http::assertSent(function ($request) {
            $body = $request->body();

            return str_contains($body, 'Cotizador_cotizar')
                && str_contains($body, '<apikey>APIKEY123</apikey>')
                && str_contains($body, '<origen>11001</origen>')
                && str_contains($body, '<destino>05001</destino>');
        });
    }

    public function test_coordinadora_crea_guia_por_soap(): void
    {
        $this->configurarCoordinadora();

        Http::fake([
            '*agw/ws/guias*' => Http::response(<<<'XML'
<?xml version="1.0" encoding="utf-8"?>
<soap:Envelope xmlns:soap="http://schemas.xmlsoap.org/soap/envelope/">
  <soap:Body>
    <Guias_generarGuiaResponse xmlns="https://sandboxbe.coordinadora.com/agw/ws/guias/1.4/server.php">
      <return>
        <codigo_remision>CO999887766</codigo_remision>
        <id_remision>555444</id_remision>
      </return>
    </Guias_generarGuiaResponse>
  </soap:Body>
</soap:Envelope>
XML),
        ]);

        $shipment = $this->envioDePrueba('coordinadora');
        $resultado = (new CoordinadoraProvider())->crearEnvio($shipment);

        $this->assertSame('CO999887766', $resultado['tracking_number']);
        $this->assertSame('CO999887766', $shipment->fresh()->tracking_number);
        $this->assertSame('555444', $shipment->fresh()->payload['id_remision']);

        Http::assertSent(fn ($request) => str_contains($request->body(), 'Guias_generarGuia')
            && str_contains($request->body(), '<nombre_destinatario>Ana Torres Ruiz</nombre_destinatario>')
            && str_contains($request->body(), '<ciudad_destinatario>Medellín</ciudad_destinatario>'));
    }

    public function test_coordinadora_tracking_remoto(): void
    {
        $this->configurarCoordinadora();

        Http::fake([
            '*agw/ws/guias*' => Http::response(<<<'XML'
<?xml version="1.0" encoding="utf-8"?>
<soap:Envelope xmlns:soap="http://schemas.xmlsoap.org/soap/envelope/">
  <soap:Body>
    <Guias_rastreoSimpleResponse xmlns="https://sandboxbe.coordinadora.com/agw/ws/guias/1.4/server.php">
      <return>
        <codigo_remision>CO999887766</codigo_remision>
        <codigo_estado>3</codigo_estado>
        <descripcion_estado>EN TRANSITO</descripcion_estado>
        <fecha_entrega></fecha_entrega>
      </return>
    </Guias_rastreoSimpleResponse>
  </soap:Body>
</soap:Envelope>
XML),
        ]);

        $resultado = (new CoordinadoraProvider())->consultarTracking('CO999887766');

        $this->assertSame('api', $resultado['source']);
        $this->assertSame('en_transito', $resultado['status']);
        $this->assertSame('en_transito', $resultado['remote']['status']);
    }

    // ── DHL ─────────────────────────────────────────────────────────────────

    public function test_dhl_cotiza_contra_su_api(): void
    {
        $this->configurarDhl();

        Http::fake([
            '*/rates' => Http::response([
                'products' => [[
                    'productName' => 'Express Worldwide',
                    'totalTransitDays' => 3,
                    'totalPrice' => [[
                        'currencyType' => 'BILLC',
                        'priceCurrency' => 'COP',
                        'price' => 61500,
                    ]],
                ]],
            ]),
        ]);

        $cotizacion = (new DHLProvider())->cotizar([
            'weight' => 2,
            'ciudad' => 'Medellín',
            'codigo_postal' => '050011',
            'pais' => 'Colombia',
        ]);

        $this->assertEquals(61500, $cotizacion['cost']);
        $this->assertEquals(3, $cotizacion['estimated_days']);
        $this->assertSame('api', $cotizacion['breakdown']['source']);

        Http::assertSent(fn ($request) => str_contains($request->url(), '/rates')
            && $request->hasHeader('Authorization')
            && str_contains($request->body(), 'receiverDetails')
            && str_contains($request->body(), 'cityName'));
    }

    public function test_dhl_sin_codigo_postal_lanza_excepcion_clara(): void
    {
        $this->configurarDhl();
        Http::fake();

        try {
            (new DHLProvider())->cotizar(['weight' => 2, 'ciudad' => 'Medellín', 'pais' => 'Colombia']);
            $this->fail('Debía lanzar ShippingException');
        } catch (ShippingException $e) {
            $this->assertStringContainsString('código postal', $e->getMessage());
        }
    }

    public function test_dhl_crea_envio_y_consulta_tracking(): void
    {
        $this->configurarDhl();

        Http::fake([
            '*/shipments' => Http::response([
                'shipmentTrackingNumber' => 'JD014100001234567890',
                'trackingUrl' => 'https://www.dhl.com/track?awb=JD0141',
                'estimatedDeliveryDate' => [
                    'estimatedDeliveryDateAndTime' => '2026-11-05T10:00:00+00:00',
                ],
            ], 201),
            '*/tracking/*' => Http::response([
                'shipments' => [[
                    'status' => 'delivered',
                    'description' => 'Delivered',
                    'events' => [
                        ['date' => '2026-11-05', 'time' => '10:15', 'description' => 'Delivered'],
                    ],
                ]],
            ]),
        ]);

        $shipment = $this->envioDePrueba('dhl');
        $resultado = (new DHLProvider())->crearEnvio($shipment);

        $this->assertSame('JD014100001234567890', $resultado['tracking_number']);
        $this->assertSame('JD014100001234567890', $shipment->fresh()->tracking_number);

        $tracking = (new DHLProvider())->consultarTracking('JD014100001234567890');

        $this->assertSame('api', $tracking['source']);
        $this->assertSame('entregado', $tracking['status']);
        $this->assertNotEmpty($tracking['remote']['events']);
    }

    // ── FedEx ───────────────────────────────────────────────────────────────

    public function test_fedex_flujo_cotizar_crear_y_rastrear(): void
    {
        $this->configurarFedex();

        Http::fake([
            '*oauth/token*' => Http::response(['access_token' => 'FDEX-TOKEN-ABC', 'expires_in' => 3600]),
            '*rate/v1/rates/quotes*' => Http::response([
                'output' => ['rateReplyDetails' => [[
                    'serviceName' => 'FedEx Express Saver',
                    'ratedShipmentDetails' => [[
                        'totalNetCharge' => 92000,
                        'currency' => 'COP',
                    ]],
                ]]],
            ]),
            '*track/v1/trackingnumbers*' => Http::response([
                'output' => ['completeTrackResults' => [[
                    'trackResults' => [[
                        'latestStatusDetail' => ['code' => 'DL', 'description' => 'Delivered'],
                    ]],
                ]]],
            ]),
            '*ship/v1/shipments*' => Http::response([
                'output' => ['transactionShipments' => [[
                    'masterTrackingNumber' => '794612345678',
                    'serviceName' => 'FedEx Ground',
                    'pieceResponses' => [[
                        'packageDocuments' => [['url' => 'https://fedex.test/label']],
                    ]],
                ]]],
            ]),
        ]);

        $cotizacion = (new FedExProvider())->cotizar([
            'weight' => 1,
            'ciudad' => 'Medellín',
            'codigo_postal' => '050011',
            'pais' => 'Colombia',
        ]);

        $this->assertEquals(92000, $cotizacion['cost']);
        $this->assertSame('api', $cotizacion['breakdown']['source']);
        $this->assertSame('FedEx Express Saver', $cotizacion['breakdown']['servicio']);

        $shipment = $this->envioDePrueba('fedex');
        $resultado = (new FedExProvider())->crearEnvio($shipment);

        $this->assertSame('794612345678', $resultado['tracking_number']);
        $this->assertSame('https://fedex.test/label', $shipment->fresh()->payload['label_url']);

        $tracking = (new FedExProvider())->consultarTracking('794612345678');

        $this->assertSame('api', $tracking['source']);
        $this->assertSame('entregado', $tracking['status']);

        Http::assertSent(fn ($request) => str_contains($request->url(), '/oauth/token')
            && $request->isForm());
    }

    // ── Inter Rapidísimo ────────────────────────────────────────────────────

    public function test_interrapidisimo_flujo_cotizar_crear_y_rastrear(): void
    {
        $this->configurarInter();

        Http::fake([
            '*Autorizacion/token*' => Http::response([
                'Access_token' => 'INTER-TOKEN-123',
                'Token_tipe' => 'bearer',
                'ExpiresIn' => 86399,
            ]),
            '*ResultadoListaCotizar*' => Http::response([
                ['NombreServicio' => 'Estándar', 'TiempoEntrega' => 4, 'Precio' => ['Valor' => 48000]],
                ['NombreServicio' => 'Exprés', 'TiempoEntrega' => 2, 'Precio' => ['Valor' => 61000]],
            ]),
            '*InsertarAdmision*' => Http::response([
                'numeroPreenvio' => 987654321,
                'IdPreenvio' => 55,
            ]),
            '*ConsultarEstadosGuiasCliente*' => Http::response([
                'listadoGuias' => [[
                    'numeroGuia' => 987654321,
                    'estados' => [[
                        'idEstadoGuia' => 11,
                        'nombreEstado' => 'ENTREGADA',
                        'fechaEstado' => '2026-11-01 10:00:00',
                    ]],
                ]],
            ]),
        ]);

        $cotizacion = (new InterrapidisimoProvider())->cotizar([
            'weight' => 2.4,
            'ciudad' => 'Medellín',
            'pais' => 'Colombia',
            'valor_declarado' => 90000,
        ]);

        $this->assertEquals(48000, $cotizacion['cost']);
        $this->assertEquals(4, $cotizacion['estimated_days']);

        Http::assertSent(fn ($request) => str_contains(
            $request->url(),
            '/ApiServInter/api/Cotizadorcliente/ResultadoListaCotizar/12345/11001000/05001000/3/90000/1/'
        ) && $request->hasHeader('x-app-signature'));

        $shipment = $this->envioDePrueba('interrapidisimo');
        $resultado = (new InterrapidisimoProvider())->crearEnvio($shipment);

        $this->assertSame('987654321', $resultado['tracking_number']);
        $this->assertSame('987654321', $shipment->fresh()->tracking_number);

        $tracking = (new InterrapidisimoProvider())->consultarTracking('987654321');

        $this->assertSame('api', $tracking['source']);
        $this->assertSame('entregado', $tracking['status']);
        $this->assertEquals(11, $tracking['remote']['codigo_estado']);

        $conexion = (new InterrapidisimoProvider())->testConnection();

        $this->assertTrue($conexion['success']);
    }

    // ── Fin a punta de cabos por el panel ───────────────────────────────────

    public function test_cotizacion_admin_con_dhl_configurado_usa_api_real(): void
    {
        $this->actingAs($this->adminUser(), 'sanctum');

        $this->putJson('/api/v1/admin/configuracion/envios', [
            'default_provider' => 'dhl',
            'credentials' => ['dhl' => [
                'api_key' => 'DHL_KEY_AKIATEST123',
                'api_secret' => 'DHL_SECRET_S3CR3T',
                'account' => '740980114',
                'origen_pais' => 'CO',
                'origen_codigo_postal' => '110111',
                'origen_ciudad' => 'Bogotá',
                'origen_direccion' => 'Carrera 1 # 2-34',
                'origen_nombre' => 'Mi Tienda',
                'origen_telefono' => '+573001234567',
            ]],
        ])->assertStatus(200);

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

        $respuesta = $this->getJson(
            '/api/v1/admin/envios/cotizar?carrier=dhl&weight=2&ciudad=Medell%C3%ADn&codigo_postal=050011&pais=Colombia'
        )->assertStatus(200);

        $this->assertEquals(52000, $respuesta->json('data.cost'));
        $this->assertSame('api', $respuesta->json('data.breakdown.source'));

        Http::assertSent(fn ($request) => str_contains($request->url(), '/rates'));
    }

    public function test_tracking_publico_enriquece_con_api_del_transportista(): void
    {
        $this->configurarDhl();

        $shipment = $this->envioDePrueba('dhl');
        $shipment->update([
            'tracking_number' => 'JD014100009999999999',
            'status' => 'en_transito',
        ]);

        Http::fake([
            '*/tracking/*' => Http::response([
                'shipments' => [[
                    'status' => 'delivered',
                    'description' => 'Delivered',
                ]],
            ]),
        ]);

        $respuesta = $this->getJson('/api/v1/envios/tracking/JD014100009999999999')
            ->assertStatus(200);

        $this->assertSame('entregado', $respuesta->json('data.status'));
        $this->assertSame('api', $respuesta->json('data.source'));
        $this->assertSame('delivered', $respuesta->json('data.remote.raw_status'));
    }
}
