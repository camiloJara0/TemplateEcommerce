<?php

namespace App\Services\Shipping;

use App\Models\Shipment;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

class InterrapidisimoProvider extends BaseStubProvider
{
    public function name(): string
    {
        return 'interrapidisimo';
    }

    public function credencialesRequeridas(): array
    {
        return ['usuario', 'clave', 'api_key', 'cliente_id', 'origen_ciudad'];
    }

    public function cotizar(array $datos): array
    {
        if (!$this->configValida()) {
            return parent::cotizar($datos);
        }

        $simulada = parent::cotizar($datos);
        $cfg = $this->configurar();

        $url = $this->baseUrl()
            . $this->ruta('ApiServInter', '/api/Cotizadorcliente/ResultadoListaCotizar')
            . '/' . rawurlencode((string) $cfg['cliente_id'])
            . '/' . rawurlencode($this->dane8((string) $cfg['origen_ciudad']))
            . '/' . rawurlencode($this->dane8((string) ($datos['ciudad'] ?? '')))
            . '/' . max(1, (int) ceil($this->pesoCobrable($datos)))
            . '/' . max(0, (int) round((float) ($datos['valor_declarado'] ?? 0)))
            . '/' . (int) ($cfg['tipo_entrega'] ?? 1)
            . '/' . rawurlencode(now()->format('d-m-Y'));

        $body = $this->get($url);

        $servicios = $this->serviciosDesde($body);

        if ($servicios === []) {
            throw new ShippingException(
                'Inter Rapidísimo: sin resultados de cotización: ' . mb_substr(json_encode($body), 0, 300)
            );
        }

        $mejor = $this->mejorServicio($servicios);
        $cost = $this->precioServicio($mejor);

        if ($cost === null) {
            throw new ShippingException(
                'Inter Rapidísimo: la respuesta no incluye precio: ' . mb_substr(json_encode($mejor), 0, 300)
            );
        }

        $dias = (int) ($mejor['TiempoEntrega'] ?? 0) ?: null;

        return array_merge($simulada, [
            'cost' => $cost,
            'estimated_days' => $dias ?: $simulada['estimated_days'],
            'breakdown' => array_merge($simulada['breakdown'], [
                'source' => 'api',
                'servicio' => $mejor['NombreServicio'] ?? null,
                'fecha_entrega' => $mejor['FechaEntrega'] ?? null,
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

        $destinatario = trim((string) ($shipment->destinatario ?: 'CLIENTE'));
        $partes = preg_split('/\s+/', $destinatario) ?: ['CLIENTE'];

        $payload = [
            'IdClienteCredito' => (int) $cfg['cliente_id'],
            'IdTipoEntrega' => (int) ($cfg['tipo_entrega'] ?? 1),
            'AplicaContrapago' => false,
            'IdServicio' => (int) ($cfg['servicio_id'] ?? 1),
            'Peso' => round(max(0.1, (float) ($shipment->weight ?? 0)), 2),
            'Largo' => (int) ($shipment->payload['largo'] ?? $paquete['largo']),
            'Ancho' => (int) ($shipment->payload['ancho'] ?? $paquete['ancho']),
            'Alto' => (int) ($shipment->payload['alto'] ?? $paquete['alto']),
            'DiceContener' => 'PAQUETE',
            'ValorDeclarado' => (float) ($shipment->order?->total ?? $shipment->cost ?? 0),
            'IdTipoEnvio' => (int) ($cfg['tipo_envio'] ?? 1),
            'IdFormaPago' => 2,
            'NumeroPieza' => 1,
            'Destinatario' => [
                'tipoDocumento' => 'CC',
                'numeroDocumento' => '0',
                'nombre' => $partes[0] ?? 'CLIENTE',
                'primerApellido' => $partes[1] ?? '',
                'segundoApellido' => $partes[2] ?? '',
                'telefono' => (string) ($direccion?->telefono ?? ''),
                'direccion' => (string) $shipment->direccion,
                'idDestinatario' => 0,
                'idRemitente' => 0,
                'idLocalidad' => 0,
                'codigoDANE' => $this->dane8((string) $shipment->ciudad),
                'Correo' => (string) ($shipment->order?->user?->email ?? ''),
                'ConvenioDestinatario' => '',
            ],
            'Observaciones' => 'Envío tienda en línea',
        ];

        $body = $this->post(
            $this->ruta('ApiVentaCredito', '/api/Admision/InsertarAdmision'),
            $payload,
            'crear el envío'
        );

        $guia = $body['numeroPreenvio'] ?? ($body['NumeroPreenvio'] ?? null);

        if (!$guia) {
            throw new ShippingException(
                'Inter Rapidísimo: la API no devolvió número de guía: ' . mb_substr(json_encode($body), 0, 300)
            );
        }

        $shipment->update([
            'tracking_number' => (string) $guia,
            'status' => 'en_preparacion',
            'estimated_delivery' => now()->addDays($this->estimatedDays())->toDateString(),
            'payload' => array_merge($shipment->payload ?? [], [
                'created' => now()->toDateTimeString(),
                'source' => 'api',
                'id_preenvio' => $body['IdPreenvio'] ?? null,
            ]),
        ]);

        return [
            'tracking_number' => (string) $guia,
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

        if (!ctype_digit($trackingNumber)) {
            return $local;
        }

        try {
            $body = $this->post($this->ruta('ApiVentaCredito', '/api/ClientesCredito/ConsultarEstadosGuiasCliente'), [
                'idCliente' => (int) $this->configurar()['cliente_id'],
                'numeroGuias' => [(int) $trackingNumber],
            ], 'consultar el tracking');
        } catch (\Throwable $e) {
            return $local;
        }

        $guia = $body['listadoGuias'][0] ?? null;
        $estado = is_array($guia) ? ($guia['estados'][0] ?? null) : null;

        if (!is_array($estado)) {
            return $local;
        }

        $id = (int) ($estado['idEstadoGuia'] ?? 0);
        $nombre = mb_strtolower((string) ($estado['nombreEstado'] ?? ''));

        $mapeado = match ($id) {
            1 => 'despachado',
            2, 3, 18, 31 => 'en_transito',
            11 => 'entregado',
            15 => 'cancelado',
            default => null,
        };

        if ($mapeado === null) {
            if (str_contains($nombre, 'entregad')) {
                $mapeado = 'entregado';
            } elseif (str_contains($nombre, 'anulad') || str_contains($nombre, 'cancel')) {
                $mapeado = 'cancelado';
            } elseif (str_contains($nombre, 'transit') || str_contains($nombre, 'distribuc')) {
                $mapeado = 'en_transito';
            }
        }

        return array_merge($local, [
            'source' => 'api',
            'status' => $mapeado ?: $local['status'],
            'remote' => [
                'status' => $mapeado,
                'raw_status' => $estado['nombreEstado'] ?? null,
                'codigo_estado' => $estado['idEstadoGuia'] ?? null,
                'messages' => array_filter([
                    ($estado['nombreEstado'] ?? null) . ' - ' . ($estado['fechaEstado'] ?? ''),
                ]),
                'estimated_delivery' => null,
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
            'message' => 'Conexión exitosa (token de acceso obtenido, ' . strlen($token) . ' caracteres).',
        ];
    }

    private function baseUrl(): string
    {
        return rtrim((string) (config("shipping.providers.{$this->name()}.base_url") ?: 'https://www3.interrapidisimo.com'), '/');
    }

    /**
     * Rutas: segmento del recurso + camino. Con sufijo 'stg' en el segmento
     * cuando base_url apunta a staging (contiene 'stg').
     */
    private function ruta(string $segmento, string $camino): string
    {
        $esStaging = str_contains($this->baseUrl(), 'stg');

        return '/' . $segmento . ($esStaging ? 'stg' : '') . $camino;
    }

    /**
     * Token de acceso (Basic + x-app-signature), cacheado 12 h.
     */
    private function token(): string
    {
        $cfg = $this->configurar();
        $base = $this->baseUrl();
        $clave = 'inter_token_' . md5($cfg['usuario'] . '|' . $cfg['api_key'] . '|' . $base);

        return Cache::remember($clave, now()->addHours(12), function () use ($cfg, $base) {
            $url = $base . $this->ruta('ApiVentaCredito', '/Autorizacion/token');

            try {
                $respuesta = Http::timeout(20)
                    ->withBasicAuth($cfg['usuario'], $cfg['clave'])
                    ->withHeaders(['x-app-signature' => (string) $cfg['api_key']])
                    ->send('GET', $url, ['form_params' => ['grant_type' => 'password']]);
            } catch (\Throwable $e) {
                throw new ShippingException('Inter Rapidísimo: ' . $e->getMessage());
            }

            if ($respuesta->failed()) {
                throw new ShippingException(
                    "Inter Rapidísimo: token HTTP {$respuesta->status()}: "
                    . mb_substr(strip_tags($respuesta->body()), 0, 200)
                );
            }

            $json = (array) $respuesta->json();
            $token = $json['Access_token'] ?? $json['access_token'] ?? null;

            if (!$token) {
                throw new ShippingException('Inter Rapidísimo: la respuesta no incluye Access_token');
            }

            return (string) $token;
        });
    }

    /**
     * @return array<string, string>
     */
    private function headers(string $token): array
    {
        return [
            'Accept' => 'application/json',
            'x-app-signature' => (string) $this->configurar()['api_key'],
            'x-app-security_token' => 'Bearer ' . $token,
        ];
    }

    private function get(string $url): array
    {
        $token = $this->token();

        try {
            $respuesta = Http::timeout(30)->withHeaders($this->headers($token))->get($url);
        } catch (\Throwable $e) {
            throw new ShippingException('Inter Rapidísimo: ' . $e->getMessage());
        }

        if ($respuesta->failed()) {
            throw new ShippingException(
                "Inter Rapidísimo: HTTP {$respuesta->status()}: " . mb_substr(strip_tags($respuesta->body()), 0, 300)
            );
        }

        return (array) $respuesta->json();
    }

    private function post(string $ruta, array $payload, string $accion): array
    {
        $token = $this->token();

        try {
            $respuesta = Http::timeout(30)
                ->withHeaders($this->headers($token))
                ->asJson()
                ->post($this->baseUrl() . $ruta, $payload);
        } catch (\Throwable $e) {
            throw new ShippingException('Inter Rapidísimo: ' . $e->getMessage());
        }

        if ($respuesta->failed()) {
            throw new ShippingException(
                "Inter Rapidísimo: no se pudo {$accion} (HTTP {$respuesta->status()}): "
                . mb_substr(strip_tags($respuesta->body()), 0, 300)
            );
        }

        return (array) $respuesta->json();
    }

    private function serviciosDesde($body): array
    {
        if (!is_array($body)) {
            return [];
        }

        foreach (['data', 'Data', 'resultado', 'Resultados', 'listadoGuias'] as $clave) {
            if (isset($body[$clave]) && is_array($body[$clave])) {
                $body = $body[$clave];
                break;
            }
        }

        if (isset($body['Precio'])) {
            return [$body];
        }

        $servicios = [];

        foreach ($body as $item) {
            if (is_array($item)) {
                $servicios[] = $item;
            }
        }

        return $servicios;
    }

    /**
     * Servicio con menor precio.
     */
    private function mejorServicio(array $servicios): array
    {
        $mejor = null;
        $precioMejor = null;

        foreach ($servicios as $servicio) {
            $precio = $this->precioServicio($servicio);

            if ($precio !== null && ($precioMejor === null || $precio < $precioMejor)) {
                $mejor = $servicio;
                $precioMejor = $precio;
            }
        }

        return $mejor ?? $servicios[0];
    }

    private function precioServicio(array $servicio): ?float
    {
        if (isset($servicio['Precio']['Valor'])) {
            return (float) $servicio['Precio']['Valor'];
        }

        if (isset($servicio['Precio']) && is_numeric($servicio['Precio'])) {
            return (float) $servicio['Precio'];
        }

        if (isset($servicio['valor']) && is_numeric($servicio['valor'])) {
            return (float) $servicio['valor'];
        }

        return null;
    }
}
