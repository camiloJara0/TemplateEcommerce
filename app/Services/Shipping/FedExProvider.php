<?php

namespace App\Services\Shipping;

use App\Models\Shipment;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

class FedExProvider extends BaseStubProvider
{
    public function name(): string
    {
        return 'fedex';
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
        $body = $this->rate($this->payloadRate($datos));

        $detalles = (array) ($body['output']['rateReplyDetails'] ?? []);

        if ($detalles === []) {
            throw new ShippingException('FedEx: la API no devolvió tarifas');
        }

        $mejor = null;

        foreach ($detalles as $detalle) {
            foreach ((array) ($detalle['ratedShipmentDetails'] ?? []) as $rated) {
                if (!isset($rated['totalNetCharge'])) {
                    continue;
                }

                $candidato = [
                    'cost' => (float) $rated['totalNetCharge'],
                    'moneda' => $rated['currency'] ?? ($detalle['currency'] ?? null),
                    'servicio' => $detalle['serviceName'] ?? ($detalle['serviceType'] ?? null),
                ];

                if ($mejor === null || $candidato['cost'] < $mejor['cost']) {
                    $mejor = $candidato;
                }
            }
        }

        if ($mejor === null) {
            throw new ShippingException('FedEx: la respuesta de tarifas no incluye precio');
        }

        return array_merge($simulada, [
            'cost' => $mejor['cost'],
            'breakdown' => array_merge($simulada['breakdown'], [
                'source' => 'api',
                'servicio' => $mejor['servicio'],
                'moneda' => $mejor['moneda'],
                'estimated_days_source' => 'zona',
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
            'labelResponseOptions' => 'URL',
            'accountNumber' => ['value' => (string) $cfg['account']],
            'requestedShipment' => [
                'shipper' => $this->parteRemitente(),
                'recipients' => [[
                    'address' => $this->direccionTexto(
                        (string) $shipment->direccion,
                        (string) $shipment->ciudad,
                        (string) ($shipment->codigo_postal ?? ''),
                        $this->isoPais($direccion?->pais ?: 'Colombia')
                    ),
                    'contact' => [
                        'personName' => (string) ($shipment->destinatario ?: 'CLIENTE'),
                        'phoneNumber' => (string) (($direccion?->telefono) ?: $cfg['origen_telefono']),
                    ],
                ]],
                'pickupType' => 'DROPOFF_AT_FEDEX_LOCATION',
                'serviceType' => (string) ($cfg['service_type'] ?? 'FEDEX_EXPRESS_SAVER'),
                'packagingType' => 'YOUR_PACKAGING',
                'shippingChargesPayment' => ['paymentType' => 'SENDER'],
                'labelSpecification' => [
                    'imageType' => 'PDF',
                    'labelStockType' => 'PAPER_85X11_TOP_HALF_LABEL',
                ],
                'requestedPackageLineItems' => [[
                    'sequenceNumber' => 1,
                    'weight' => [
                        'units' => 'KG',
                        'value' => round(max(0.1, (float) ($shipment->weight ?? 0)), 2),
                    ],
                    'dimensions' => [
                        'length' => (int) ($shipment->payload['largo'] ?? $paquete['largo']),
                        'width' => (int) ($shipment->payload['ancho'] ?? $paquete['ancho']),
                        'height' => (int) ($shipment->payload['alto'] ?? $paquete['alto']),
                        'units' => 'CM',
                    ],
                ]],
            ],
        ];

        $respuesta = $this->post('/ship/v1/shipments', $payload, 'crear el envío');

        $envio = $respuesta['output']['transactionShipments'][0] ?? null;
        $tracking = is_array($envio) ? ($envio['masterTrackingNumber'] ?? null) : null;

        if (!$tracking) {
            throw new ShippingException(
                'FedEx: la API no devolvió número de guía: ' . mb_substr(json_encode($respuesta), 0, 300)
            );
        }

        $label = $envio['pieceResponses'][0]['packageDocuments'][0]['url'] ?? null;

        $shipment->update([
            'tracking_number' => (string) $tracking,
            'status' => 'en_preparacion',
            'estimated_delivery' => now()->addDays($this->estimatedDays())->toDateString(),
            'payload' => array_merge($shipment->payload ?? [], [
                'created' => now()->toDateTimeString(),
                'source' => 'api',
                'label_url' => $label,
                'servicio' => $envio['serviceName'] ?? null,
            ]),
        ]);

        return [
            'tracking_number' => (string) $tracking,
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
            $body = $this->post('/track/v1/trackingnumbers', [
                'includeDetailedScans' => true,
                'trackingInfo' => [[
                    'trackingNumberInfo' => ['trackingNumber' => $trackingNumber],
                ]],
            ], 'consultar el tracking');
        } catch (\Throwable $e) {
            return $local;
        }

        $track = $body['output']['completeTrackResults'][0]['trackResults'][0] ?? null;

        if (!is_array($track)) {
            return $local;
        }

        $codigo = (string) ($track['latestStatusDetail']['code'] ?? '');
        $descripcion = (string) ($track['latestStatusDetail']['description']
            ?? ($track['latestStatusDetail']['statusByLocale'] ?? ''));

        $estado = match ($codigo) {
            'DL' => 'entregado',
            'IT', 'PU', 'AR' => 'en_transito',
            default => null,
        };

        $texto = mb_strtolower($descripcion);

        if ($estado === null && str_contains($texto, 'deliver')) {
            $estado = 'entregado';
        } elseif ($estado === null && (str_contains($texto, 'transit') || str_contains($texto, 'picked up'))) {
            $estado = 'en_transito';
        }

        $ventana = $track['estimatedDeliveryTimeWindow']['window']['begins'] ?? null;

        return array_merge($local, [
            'source' => 'api',
            'status' => $estado ?: $local['status'],
            'remote' => [
                'status' => $estado,
                'raw_status' => $codigo ?: ($descripcion ?: null),
                'messages' => array_filter([$descripcion]),
                'estimated_delivery' => $ventana ? \Illuminate\Support\Carbon::parse($ventana)->toDateString() : null,
            ],
        ]);
    }

    public function testConnection(): array
    {
        if (!$this->configValida()) {
            return $this->testConnectionIncompleta();
        }

        try {
            $token = $this->token();
        } catch (\Throwable $e) {
            return ['success' => false, 'message' => $e->getMessage()];
        }

        return [
            'success' => true,
            'message' => 'Conexión exitosa (token OAuth, ' . strlen($token) . ' caracteres).',
        ];
    }

    private function baseUrl(): string
    {
        return rtrim((string) (config("shipping.providers.{$this->name()}.base_url") ?: 'https://apis-sandbox.fedex.com'), '/');
    }

    /**
     * Token OAuth client_credentials (cacheado ~50 min).
     */
    private function token(): string
    {
        $cfg = $this->configurar();
        $clave = 'fedex_token_' . md5($cfg['api_key'] . '|' . $cfg['api_secret'] . '|' . $cfg['base_url']);

        return Cache::remember($clave, now()->addMinutes(50), function () use ($cfg) {
            try {
                $respuesta = Http::timeout(20)
                    ->asForm()
                    ->withBasicAuth($cfg['api_key'], $cfg['api_secret'])
                    ->post($this->baseUrl() . '/oauth/token', [
                        'grant_type' => 'client_credentials',
                        'client_id' => $cfg['api_key'],
                        'client_secret' => $cfg['api_secret'],
                    ]);
            } catch (\Throwable $e) {
                throw new ShippingException('FedEx: ' . $e->getMessage());
            }

            if ($respuesta->failed()) {
                throw new ShippingException(
                    'FedEx: no se pudo obtener el token (HTTP ' . $respuesta->status() . '): '
                    . mb_substr(strip_tags($respuesta->body()), 0, 300)
                );
            }

            $token = $respuesta->json('access_token');

            if (!$token) {
                throw new ShippingException('FedEx: la respuesta no incluye access_token');
            }

            return (string) $token;
        });
    }

    private function payloadRate(array $datos): array
    {
        $cfg = $this->configurar();
        $paquete = $this->paqueteDefault();

        $ciudadDestino = trim((string) ($datos['ciudad'] ?? ''));
        $postalDestino = trim((string) ($datos['codigo_postal'] ?? ''));

        if ($ciudadDestino === '') {
            throw new ShippingException('FedEx: falta la ciudad destino (ciudad)');
        }

        if ($postalDestino === '') {
            throw new ShippingException('FedEx: falta el código postal destino (codigo_postal)');
        }

        return [
            'accountNumber' => ['value' => (string) $cfg['account']],
            'requestedShipment' => [
                'shipper' => $this->parteRemitente(),
                'recipient' => [
                    'address' => $this->direccionTexto(
                        (string) (($datos['direccion'] ?? '') ?: $cfg['origen_direccion']),
                        $ciudadDestino,
                        $postalDestino,
                        $this->isoPais(($datos['pais'] ?? '') ?: 'Colombia')
                    ),
                    'contact' => [
                        'personName' => (string) (($datos['destinatario'] ?? '') ?: 'CLIENTE'),
                        'phoneNumber' => (string) (($datos['telefono'] ?? '') ?: $cfg['origen_telefono']),
                    ],
                ],
                'pickupType' => 'DROPOFF_AT_FEDEX_LOCATION',
                'rateRequestType' => ['LIST', 'ACCOUNT'],
                'packagingType' => 'YOUR_PACKAGING',
                'requestedPackageLineItems' => [[
                    'sequenceNumber' => 1,
                    'weight' => [
                        'units' => 'KG',
                        'value' => round($this->pesoCobrable($datos), 2),
                    ],
                    'dimensions' => [
                        'length' => (int) ($datos['largo'] ?? $paquete['largo']),
                        'width' => (int) ($datos['ancho'] ?? $paquete['ancho']),
                        'height' => (int) ($datos['alto'] ?? $paquete['alto']),
                        'units' => 'CM',
                    ],
                ]],
            ],
        ];
    }

    private function parteRemitente(): array
    {
        $cfg = $this->configurar();

        return [
            'address' => $this->direccionTexto(
                (string) $cfg['origen_direccion'],
                (string) $cfg['origen_ciudad'],
                (string) $cfg['origen_codigo_postal'],
                $this->isoPais((string) $cfg['origen_pais'])
            ),
            'contact' => [
                'personName' => (string) $cfg['origen_nombre'],
                'phoneNumber' => (string) $cfg['origen_telefono'],
            ],
        ];
    }

    private function direccionTexto(string $calle, string $ciudad, string $postal, string $pais): array
    {
        return [
            'streetLines' => [$calle],
            'city' => $ciudad,
            'postalCode' => $postal,
            'countryCode' => $pais,
        ];
    }

    private function rate(array $payload): array
    {
        return $this->post('/rate/v1/rates/quotes', $payload, 'cotizar');
    }

    private function post(string $ruta, array $payload, string $accion): array
    {
        try {
            $token = $this->token();
        } catch (ShippingException $e) {
            throw $e;
        }

        try {
            $respuesta = Http::timeout(30)
                ->withToken($token)
                ->asJson()
                ->post($this->baseUrl() . $ruta, $payload);
        } catch (\Throwable $e) {
            throw new ShippingException('FedEx: ' . $e->getMessage());
        }

        if ($respuesta->failed()) {
            throw new ShippingException(
                "FedEx: no se pudo {$accion} (HTTP {$respuesta->status()}): "
                . mb_substr(strip_tags($respuesta->body()), 0, 300)
            );
        }

        $body = (array) $respuesta->json();

        if (!empty($body['errors'])) {
            $error = $body['errors'][0] ?? [];
            $mensaje = $error['message'] ?? ($error['code'] ?? 'error desconocido');

            throw new ShippingException("FedEx: {$mensaje}");
        }

        return $body;
    }
}
