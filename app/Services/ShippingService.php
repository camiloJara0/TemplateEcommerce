<?php

namespace App\Services;

use App\Enums\OrderStatusEnum;
use App\Enums\ShippingStatusEnum;
use App\Models\Address;
use App\Models\Cart;
use App\Models\Order;
use App\Models\Shipment;
use App\Models\ShipmentEvent;
use App\Models\User;
use App\Services\Shipping\ShippingException;
use App\Services\Shipping\ShippingProvider;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

class ShippingService
{
    protected const DESCRIPCIONES_EVENTOS = [
        'pendiente' => 'Envío registrado',
        'en_preparacion' => 'Paquete en preparación',
        'despachado' => 'Paquete despachado por la transportadora',
        'en_transito' => 'Paquete en tránsito hacia el destino',
        'entregado' => 'Paquete entregado al destinatario',
        'cancelado' => 'Envío cancelado',
    ];

    public function proveedor(?string $nombre = null): ShippingProvider
    {
        $nombre = $nombre ?: config('shipping.default');

        $clase = config("shipping.class_map.{$nombre}");

        if (!$clase || !class_exists($clase)) {
            throw new ShippingException("Proveedor de envío '{$nombre}' no soportado");
        }

        return app($clase);
    }

    public function carriersDisponibles(): array
    {
        return array_keys(config('shipping.class_map', []));
    }

    /**
     * Carrier activo (panel → Envíos → Proveedores; guarda en la BD y se
     * carga en config('shipping.default') en cada request).
     */
    public function carrierActivo(): string
    {
        $default = config('shipping.default');

        if (!$default || !isset(config('shipping.class_map')[$default])) {
            $default = array_key_first(config('shipping.class_map', [])) ?: 'servientrega';
        }

        return $default;
    }

    public function cotizar(array $datos, ?string $carrier = null): array
    {
        if ($carrier) {
            return $this->proveedor($carrier)->cotizar($datos);
        }

        $cotizaciones = [];

        foreach ($this->carriersDisponibles() as $nombre) {
            try {
                $cotizaciones[] = $this->proveedor($nombre)->cotizar($datos);
            } catch (\Throwable $e) {
                continue;
            }
        }

        usort($cotizaciones, fn ($a, $b) => $a['cost'] <=> $b['cost']);

        return $cotizaciones;
    }

    public function cotizarParaPedido(Order $order, ?string $carrier = null): array
    {
        if (!$order->address) {
            throw new ShippingException('El pedido no tiene dirección de envío');
        }

        $peso = $this->pesoReal($order);

        return $this->cotizar($this->datosDePedido($order, $peso), $carrier);
    }

    /**
     * Cotización para el checkout: única opción = carrier activo
     * (shipping_default_provider). Con credenciales usa la API real; si la API
     * falla cae a la simulada (modo híbrido, nunca rompe el checkout).
     * Cachea 60 s para que preview y creación del pedido cobren lo mismo.
     */
    public function cotizarCheckout(Cart $cart, ?Address $address): ?array
    {
        if (!$address) {
            return null;
        }

        $carrier = $this->carrierActivo();
        $peso = $this->pesoCarrito($cart);

        $datos = [
            'weight' => $peso,
            'ciudad' => $address->ciudad,
            'pais' => $address->pais,
            'codigo_postal' => $address->codigo_postal,
            'direccion' => $address->direccion,
            'valor_declarado' => round($cart->subtotal(), 2),
            'destinatario' => $cart->user?->nombre,
        ];

        $clave = 'checkout_quote_' . md5(implode('|', [
            $carrier,
            (string) $address->ciudad,
            (string) $address->codigo_postal,
            (string) $address->pais,
            (string) $peso,
            (string) $datos['valor_declarado'],
        ]));

        return Cache::remember($clave, now()->addMinute(), function () use ($datos, $carrier) {
            try {
                $quote = $this->proveedor($carrier)->cotizar($datos);
            } catch (ShippingException $e) {
                Log::warning("Cotización de checkout cayó a simulada ({$carrier}): " . $e->getMessage());
                $quote = $this->proveedor($carrier)->cotizarSimulada($datos);
                $quote['breakdown']['motivo_fallback'] = $e->getMessage();
            }

            if (!isset($quote['breakdown']['source'])) {
                $quote['breakdown']['source'] = 'simulado';
            }

            return $quote;
        });
    }

    /**
     * Peso total del carrito (peso del producto × cantidad).
     */
    protected function pesoCarrito(Cart $cart): float
    {
        return (float) $cart->items()->get()->sum(
            fn ($item) => (float) ($item->product?->weight ?? 0) * $item->quantity
        );
    }

    public function crearEnvio(Order $order, ?string $carrier = null): Shipment
    {
        $carrier = $carrier ?: $this->carrierActivo();

        if (!$order->address) {
            throw new ShippingException('El pedido no tiene dirección de envío');
        }

        if ($order->shipments()->exists()) {
            throw new ShippingException('El pedido ya tiene un envío asociado');
        }

        $direccion = $order->address;
        $peso = $this->pesoReal($order);

        $cotizacion = $this->cotizar($this->datosDePedido($order, $peso), $carrier);

        $shipment = Shipment::create([
            'order_id' => $order->id,
            'shipping_method_id' => $order->shipping_method_id,
            'carrier' => $carrier,
            'status' => 'pendiente',
            'destinatario' => $order->user?->nombre,
            'direccion' => $direccion->direccion,
            'ciudad' => $direccion->ciudad,
            'departamento' => $direccion->departamento ?? null,
            'codigo_postal' => $direccion->codigo_postal,
            'weight' => $peso,
            'cost' => $cotizacion['cost'] ?? null,
        ]);

        $this->proveedor($carrier)->crearEnvio($shipment);

        $this->registrarEvento($shipment, 'en_preparacion', $direccion->ciudad);

        $order->update(['shipping_status' => ShippingStatusEnum::EN_PREPARACION->value]);

        return $shipment->fresh();
    }

    public function consultarTracking(string $trackingNumber): array
    {
        $shipment = Shipment::where('tracking_number', $trackingNumber)
            ->with(['events', 'order:id,numero,shipping_status'])
            ->first();

        if (!$shipment) {
            throw new ShippingException('Envío no encontrado');
        }

        $resultado = [
            'tracking_number' => $shipment->tracking_number,
            'carrier' => $shipment->carrier,
            'status' => $shipment->status,
            'order_numero' => $shipment->order?->numero,
            'destinatario' => $shipment->destinatario,
            'ciudad' => $shipment->ciudad,
            'estimated_delivery' => $shipment->estimated_delivery?->toDateString(),
            'delivered_at' => $shipment->delivered_at?->toDateTimeString(),
            'updated_at' => $shipment->updated_at?->toDateTimeString(),
            'source' => 'local',
            'tracking_url' => $this->urlDeSeguimiento($shipment->carrier, $trackingNumber),
            'events' => $shipment->events
                ->sortByDesc('occurred_at')
                ->values()
                ->map(fn (ShipmentEvent $evento) => [
                    'status' => $evento->status,
                    'description' => $evento->description,
                    'location' => $evento->location,
                    'date' => $evento->occurred_at?->toDateTimeString(),
                ]),
        ];

        // Enriquecer con el estado en vivo del transportista (si tiene API).
        try {
            $remoto = $this->proveedor($shipment->carrier)->consultarTracking($trackingNumber);
        } catch (\Throwable $e) {
            $remoto = null;
        }

        if (is_array($remoto) && ($remoto['source'] ?? '') === 'api') {
            $resultado['source'] = 'api';
            $resultado['remote'] = $remoto['remote'] ?? null;

            if (!empty($remoto['remote']['status'])) {
                $resultado['status'] = $remoto['remote']['status'];
            }

            if (!empty($remoto['remote']['estimated_delivery'])) {
                $resultado['estimated_delivery'] = $remoto['remote']['estimated_delivery'];
            }

            if (!empty($remoto['remote']['tracking_url'])) {
                $resultado['tracking_url'] = $remoto['remote']['tracking_url'];
            }

            if (!empty($remoto['remote']['events']) && is_array($remoto['remote']['events'])) {
                $resultado['events'] = $this->fusionarEventos(
                    $resultado['events'],
                    collect($remoto['remote']['events'])
                );
            }
        }

        return $resultado;
    }

    /**
     * Une los eventos locales con los reportados en vivo por el transportista,
     * normalizados a { status, description, location, date } en orden descendente.
     */
    private function fusionarEventos($locales, $remotos): array
    {
        $normalizados = $remotos->map(fn (array $evento) => [
            'status' => $evento['status'] ?? null,
            'description' => $evento['description'] ?? null,
            'location' => $evento['location'] ?? null,
            'date' => $evento['date'] ?? null,
        ]);

        return $normalizados
            ->merge($locales)
            ->unique(fn (array $evento) => mb_strtolower(trim((string) ($evento['description'] ?? ''))).'|'.($evento['date'] ?? ''))
            ->sortByDesc(fn (array $evento) => (string) ($evento['date'] ?? ''))
            ->values()
            ->all();
    }

    /**
     * Página pública de rastreo del transportista (config shipping.tracking_urls).
     */
    private function urlDeSeguimiento(string $carrier, string $trackingNumber): ?string
    {
        $plantilla = config("shipping.tracking_urls.{$carrier}");
        if (!$plantilla) {
            return null;
        }

        return str_replace(':numero', rawurlencode($trackingNumber), $plantilla);
    }

    public function actualizarEstado(Shipment $shipment, string $estado): Shipment
    {
        $permitidos = ['en_preparacion', 'despachado', 'en_transito', 'entregado'];

        if (!in_array($estado, $permitidos, true)) {
            throw new ShippingException('Estado de envío no válido');
        }

        if ($shipment->status === $estado) {
            return $shipment;
        }

        $shipment->update([
            'status' => $estado,
            'delivered_at' => $estado === 'entregado' ? now() : $shipment->delivered_at,
        ]);

        $this->registrarEvento($shipment, $estado, $shipment->ciudad);

        $order = $shipment->order;
        $order->update(['shipping_status' => $estado]);

        $this->sincronizarPedido($order, $estado);

        return $shipment->fresh();
    }

    public function cancelar(Shipment $shipment): Shipment
    {
        if (in_array($shipment->status, ['entregado', 'cancelado'], true)) {
            throw new ShippingException('No se puede cancelar un envío entregado o ya cancelado');
        }

        $this->proveedor($shipment->carrier)->cancelarEnvio($shipment);

        $this->registrarEvento($shipment, 'cancelado', $shipment->ciudad);

        $shipment->order->update(['shipping_status' => 'cancelado']);

        return $shipment->fresh();
    }

    public function registrarEvento(Shipment $shipment, string $estado, ?string $ubicacion = null): ShipmentEvent
    {
        return ShipmentEvent::create([
            'shipment_id' => $shipment->id,
            'status' => $estado,
            'description' => self::DESCRIPCIONES_EVENTOS[$estado] ?? ucfirst(str_replace('_', ' ', $estado)),
            'location' => $ubicacion,
            'occurred_at' => now(),
        ]);
    }

    protected function pesoReal(Order $order): float
    {
        return (float) $order->items->sum(
            fn ($item) => (float) ($item->product?->weight ?? 0) * $item->quantity
        );
    }

    /**
     * Datos de cotización completos para las APIs reales de transportistas.
     *
     * @return array<string, mixed>
     */
    protected function datosDePedido(Order $order, float $peso): array
    {
        $direccion = $order->address;

        return [
            'weight' => $peso,
            'ciudad' => $direccion->ciudad,
            'pais' => $direccion->pais,
            'codigo_postal' => $direccion->codigo_postal,
            'direccion' => $direccion->direccion,
            'telefono' => $direccion->telefono,
            'valor_declarado' => (float) $order->total,
            'destinatario' => $order->user?->nombre,
        ];
    }

    protected function sincronizarPedido(Order $order, string $estadoShipment): void
    {
        try {
            $estadoPedido = OrderStatusEnum::tryFrom($order->status);

            if ($estadoShipment === 'despachado'
                && in_array($estadoPedido, [OrderStatusEnum::PAGADO, OrderStatusEnum::PREPARANDO], true)) {
                if ($estadoPedido === OrderStatusEnum::PAGADO) {
                    app(OrderService::class)->transicionar($order, OrderStatusEnum::PREPARANDO, 'Envío en preparación');
                }
                app(OrderService::class)->transicionar($order, OrderStatusEnum::ENVIADO, 'Despachado por la transportadora');
            }

            if ($estadoShipment === 'entregado' && $estadoPedido === OrderStatusEnum::ENVIADO) {
                app(OrderService::class)->transicionar($order, OrderStatusEnum::ENTREGADO, 'Entregado al destinatario');
            }
        } catch (\DomainException $e) {
            \Illuminate\Support\Facades\Log::warning(
                "No se pudo sincronizar el pedido {$order->numero} con el envío: " . $e->getMessage()
            );
        }
    }
}
