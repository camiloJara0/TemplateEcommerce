<?php

namespace App\Services\Shipping;

use App\Models\Shipment;
use Carbon\Carbon;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

class DHLProvider extends BaseStubProvider
{
    public function name(): string
    {
        return 'dhl';
    }

    public function credencialesRequeridas(): array
    {
        return [
            'api_key', 'api_secret', 'account',
            'origen_pais', 'origen_codigo_postal', 'origen_ciudad',
            'origen_direccion', 'origen_nombre', 'origen_telefono',
        ];
    }

    public function cotizar(array $datos): array
    {
        if (!$this->configValida()) {
            return parent::cotizar($datos);
        }

        $simulada = parent::cotizar($datos);
        $productos = $this->solicitarTarifas($this->payloadCotizacion($datos));
        $tarifa = $this->mejorProducto($productos);

        return array_merge($simulada, [
            'cost' => $tarifa['cost'],
            'estimated_days' => $tarifa['estimated_days'] ?: $simulada['estimated_days'],
            'breakdown' => array_merge($simulada['breakdown'], [
                'source' => 'api',
                'servicio' => $tarifa['servicio'],
                'moneda' => $tarifa['moneda'],
            ]),
        ]);
    }

    public function crearEnvio(Shipment $shipment): array
    {
        if (!$this->configValida()) {
            return parent::crearEnvio($shipment);
        }

        $cfg = $this->configurar();
        $paquete = $this->paqueteDefault();
        $direccion = $shipment->order?->address;

        $payload = [
            'plannedShippingDateAndTime' => $this->fechaPlaneada(),
            'pickup' => ['isRequested' => false],
            'productCode' => (string) ($cfg['product_code'] ?? 'N'),
            'accounts' => [['typeCode' => 'shipper', 'number' => (string) $cfg['account']]],
            'customerDetails' => [
                'shipperDetails' => $this->datosRemitente(),
                'receiverDetails' => [
                    'postalAddress' => [
                        'addressLine1' => (string) $shipment->direccion,
                        'cityName' => (string) $shipment->ciudad,
                        'postalCode' => (string) ($shipment->codigo_postal ?? ''),
                        'countryCode' => $this->isoPais($direccion?->pais ?: 'Colombia'),
                    ],
                    'contactInformation' => [
                        'fullName' => (string) ($shipment->destinatario ?: 'CLIENTE'),
                        'phone' => (string) (($direccion?->telefono) ?: $cfg['origen_telefono']),
                    ],
                ],
            ],
            'content' => [
                'packages' => [[
                    'weight' => round(max(0.1, (float) ($shipment->weight ?? 0)), 2),
                    'dimensions' => [
                        'length' => (int) ($shipment->payload['largo'] ?? $paquete['largo']),
                        'width' => (int) ($shipment->payload['ancho'] ?? $paquete['ancho']),
                        'height' => (int) ($shipment->payload['alto'] ?? $paquete['alto']),
                    ],
                ]],
                'isCustomsDeclarable' => false,
                'description' => 'Mercancías generales',
                'unitOfMeasurement' => 'metric',
            ],
        ];

        $respuesta = $this->post($this->baseUrl() . '/shipments', $payload, 'crear el envío');

        $tracking = $respuesta['shipmentTrackingNumber'] ?? null;

        if (!$tracking) {
            throw new ShippingException(
                'DHL: la API no devolvió número de guía: ' . mb_substr(json_encode($respuesta), 0, 300)
            );
        }

        $estimated = $respuesta['estimatedDeliveryDate']['estimatedDeliveryDateAndTime'] ?? null;
        $entrega = $this->fechaDesdeTexto($estimated) ?? now()->addDays($this->estimatedDays())->toDateString();

        $shipment->update([
            'tracking_number' => $tracking,
            'status' => 'en_preparacion',
            'estimated_delivery' => $entrega,
            'payload' => array_merge($shipment->payload ?? [], [
                'created' => now()->toDateTimeString(),
                'source' => 'api',
                'tracking_url' => $respuesta['trackingUrl'] ?? null,
            ]),
        ]);

        return [
            'tracking_number' => $tracking,
            'status' => 'en_preparacion',
            'estimated_delivery' => $shipment->estimated_delivery,
        ];
    }

    public function consultarTracking(string $trackingNumber): array
    {
        $local = parent::consultarTracking($trackingNumber);

        if (!$this->configValida()) {
            return $local;
        }

        try {
            $body = $this->get($this->baseUrl() . '/tracking/' . rawurlencode($trackingNumber));
        } catch (\Throwable $e) {
            return $local;
        }

        $envio = $body['shipments'][0] ?? null;

        if (!is_array($envio)) {
            return $local;
        }

        $raw = (string) ($envio['status'] ?? '');
        $estado = match ($raw) {
            'delivered' => 'entregado',
            'transit' => 'en_transito',
            'pre-transit' => 'en_preparacion',
            default => null,
        };

        $eventos = [];
        foreach (array_slice((array) ($envio['events'] ?? []), -20) as $evento) {
            $eventos[] = [
                'date' => trim(($evento['date'] ?? '') . ' ' . ($evento['time'] ?? '')),
                'description' => $evento['description'] ?? ($evento['typeCode'] ?? null),
            ];
        }

        return array_merge($local, [
            'source' => 'api',
            'status' => $estado ?: $local['status'],
            'remote' => [
                'status' => $estado,
                'raw_status' => $raw ?: null,
                'messages' => array_filter([(string) ($envio['description'] ?? '')]),
                'events' => $eventos,
                'estimated_delivery' => null,
            ],
        ]);
    }

    public function testConnection(): array
    {
        if (!$this->configValida()) {
            return $this->testConnectionIncompleta();
        }

        $cfg = $this->configurar();

        try {
            $payload = $this->payloadCotizacion([
                'ciudad' => (string) $cfg['origen_ciudad'],
                'codigo_postal' => (string) $cfg['origen_codigo_postal'],
                'pais' => (string) $cfg['origen_pais'],
                'weight' => 1,
                'valor_declarado' => 10000,
            ]);
            $respuesta = Http::timeout(20)
                ->withBasicAuth($cfg['api_key'], $cfg['api_secret'])
                ->asJson()
                ->post($this->baseUrl() . '/rates', $payload);
        } catch (\Throwable $e) {
            return ['success' => false, 'message' => 'Error de conexión: ' . $e->getMessage()];
        }

        if ($respuesta->status() === 401 || $respuesta->status() === 403) {
            return ['success' => false, 'message' => "Credenciales DHL inválidas (HTTP {$respuesta->status()})"];
        }

        if ($respuesta->failed()) {
            return ['success' => false, 'message' => "DHL respondió HTTP {$respuesta->status()}: " . mb_substr(strip_tags($respuesta->body()), 0, 200)];
        }

        $productos = $respuesta->json('products') ?? [];

        return [
            'success' => true,
            'message' => 'Conexión exitosa. ' . count($productos) . ' producto(s) disponibles.',
        ];
    }

    private function baseUrl(): string
    {
        return rtrim((string) (config("shipping.providers.{$this->name()}.base_url") ?: 'https://express.api.dhl.com/mydhlapi'), '/');
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function solicitarTarifas(array $payload): array
    {
        $cfg = $this->configurar();

        try {
            $respuesta = Http::timeout(30)
                ->withBasicAuth($cfg['api_key'], $cfg['api_secret'])
                ->asJson()
                ->post($this->baseUrl() . '/rates', $payload);
        } catch (\Throwable $e) {
            throw new ShippingException('DHL: ' . $e->getMessage());
        }

        if ($respuesta->status() === 401 || $respuesta->status() === 403) {
            throw new ShippingException("DHL: credenciales inválidas (HTTP {$respuesta->status()})");
        }

        if ($respuesta->failed()) {
            throw new ShippingException(
                "DHL: la API respondió HTTP {$respuesta->status()}: " . mb_substr(strip_tags($respuesta->body()), 0, 300)
            );
        }

        $productos = $respuesta->json('products');

        if (!is_array($productos) || $productos === []) {
            throw new ShippingException(
                'DHL: la API no devolvió tarifas: ' . mb_substr(strip_tags($respuesta->body()), 0, 300)
            );
        }

        return $productos;
    }

    /**
     * @param array<int, array<string, mixed>> $productos
     * @return array{cost: float, moneda: ?string, estimated_days: ?int, servicio: ?string}
     */
    private function mejorProducto(array $productos): array
    {
        $producto = $productos[0] ?? [];

        $cost = null;
        $moneda = null;

        foreach ((array) ($producto['totalPrice'] ?? []) as $precio) {
            if (!is_array($precio) || !isset($precio['price'])) {
                continue;
            }

            if (($precio['currencyType'] ?? null) === 'BILLC') {
                $cost = (float) $precio['price'];
                $moneda = $precio['priceCurrency'] ?? ($precio['currency'] ?? null);
                break;
            }

            if ($cost === null) {
                $cost = (float) $precio['price'];
                $moneda = $precio['priceCurrency'] ?? ($precio['currency'] ?? null);
            }
        }

        if ($cost === null) {
            throw new ShippingException('DHL: la respuesta de tarifas no incluye precio');
        }

        $dias = isset($producto['totalTransitDays']) && is_numeric($producto['totalTransitDays'])
            ? (int) $producto['totalTransitDays']
            : $this->diasEntre($producto['deliveryCapabilities']['estimatedDeliveryDateAndTime'] ?? null);

        return [
            'cost' => $cost,
            'moneda' => $moneda,
            'estimated_days' => $dias ?: null,
            'servicio' => $producto['productName'] ?? null,
        ];
    }

    private function payloadCotizacion(array $datos): array
    {
        $cfg = $this->configurar();
        $paquete = $this->paqueteDefault();

        $ciudadDestino = trim((string) ($datos['ciudad'] ?? ''));
        $postalDestino = trim((string) ($datos['codigo_postal'] ?? ''));

        if ($ciudadDestino === '') {
            throw new ShippingException('DHL: falta la ciudad destino (ciudad)');
        }

        if ($postalDestino === '') {
            throw new ShippingException('DHL: falta el código postal destino (codigo_postal)');
        }

        return [
            'customerDetails' => [
                'shipperDetails' => [
                    'addressLine1' => (string) $cfg['origen_direccion'],
                    'cityName' => (string) $cfg['origen_ciudad'],
                    'postalCode' => (string) $cfg['origen_codigo_postal'],
                    'countryCode' => $this->isoPais((string) $cfg['origen_pais']),
                ],
                'receiverDetails' => [
                    'addressLine1' => (string) (($datos['direccion'] ?? '') ?: $cfg['origen_direccion']),
                    'cityName' => $ciudadDestino,
                    'postalCode' => $postalDestino,
                    'countryCode' => $this->isoPais(($datos['pais'] ?? '') ?: 'Colombia'),
                ],
            ],
            'accounts' => [['typeCode' => 'shipper', 'number' => (string) $cfg['account']]],
            'plannedShippingDateAndTime' => $this->fechaPlaneada(),
            'unitOfMeasurement' => 'metric',
            'isCustomsDeclarable' => false,
            'packages' => [[
                'weight' => round($this->pesoCobrable($datos), 2),
                'dimensions' => [
                    'length' => (int) ($datos['largo'] ?? $paquete['largo']),
                    'width' => (int) ($datos['ancho'] ?? $paquete['ancho']),
                    'height' => (int) ($datos['alto'] ?? $paquete['alto']),
                ],
            ]],
        ];
    }

    private function datosRemitente(): array
    {
        $cfg = $this->configurar();

        return [
            'postalAddress' => [
                'addressLine1' => (string) $cfg['origen_direccion'],
                'cityName' => (string) $cfg['origen_ciudad'],
                'postalCode' => (string) $cfg['origen_codigo_postal'],
                'countryCode' => $this->isoPais((string) $cfg['origen_pais']),
            ],
            'contactInformation' => [
                'fullName' => (string) $cfg['origen_nombre'],
                'phone' => (string) $cfg['origen_telefono'],
            ],
        ];
    }

    private function fechaPlaneada(): string
    {
        return now()->addDay()->format('Y-m-d\TH:i:s') . 'GMT-05:00';
    }

    private function diasEntre(?string $fecha): ?int
    {
        if (!$fecha) {
            return null;
        }

        try {
            $destino = Carbon::parse($fecha);

            return max(1, (int) now()->diffInDays($destino, false));
        } catch (\Throwable $e) {
            return null;
        }
    }

    private function fechaDesdeTexto(?string $fecha): ?string
    {
        if (!$fecha) {
            return null;
        }

        try {
            return Carbon::parse($fecha)->toDateString();
        } catch (\Throwable $e) {
            return null;
        }
    }

    private function post(string $url, array $payload, string $accion): array
    {
        $cfg = $this->configurar();

        try {
            $respuesta = Http::timeout(30)
                ->withBasicAuth($cfg['api_key'], $cfg['api_secret'])
                ->asJson()
                ->post($url, $payload);
        } catch (\Throwable $e) {
            throw new ShippingException('DHL: ' . $e->getMessage());
        }

        if ($respuesta->status() === 401 || $respuesta->status() === 403) {
            throw new ShippingException("DHL: credenciales inválidas (HTTP {$respuesta->status()})");
        }

        if ($respuesta->failed()) {
            throw new ShippingException(
                "DHL: no se pudo {$accion} (HTTP {$respuesta->status()}): " . mb_substr(strip_tags($respuesta->body()), 0, 300)
            );
        }

        return (array) $respuesta->json();
    }

    private function get(string $url): array
    {
        $cfg = $this->configurar();

        try {
            $respuesta = Http::timeout(20)
                ->withBasicAuth($cfg['api_key'], $cfg['api_secret'])
                ->asJson()
                ->get($url);
        } catch (\Throwable $e) {
            throw new ShippingException('DHL: ' . $e->getMessage());
        }

        if ($respuesta->failed()) {
            throw new ShippingException("DHL: tracking HTTP {$respuesta->status()}");
        }

        return (array) $respuesta->json();
    }
}
