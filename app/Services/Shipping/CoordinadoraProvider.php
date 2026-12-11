<?php

namespace App\Services\Shipping;

use App\Models\Shipment;
use App\Services\Shipping\Concerns\UsaSoap;

class CoordinadoraProvider extends BaseStubProvider
{
    use UsaSoap;

    public function name(): string
    {
        return 'coordinadora';
    }

    public function credencialesRequeridas(): array
    {
        return ['api_key', 'clave', 'cuenta', 'origen_ciudad', 'origen_nombre', 'origen_direccion', 'origen_telefono'];
    }

    public function cotizar(array $datos): array
    {
        if (!$this->configValida()) {
            return parent::cotizar($datos);
        }

        $simulada = parent::cotizar($datos);
        $cfg = $this->configurar();
        $paquete = $this->paqueteDefault();

        $peso = round($this->pesoCobrable($datos), 2);
        $valor = max(0, (int) round((float) ($datos['valor_declarado'] ?? 0)));

        $envelope = $this->envelopeCotizar($cfg, [
            'origen' => $this->dane5((string) $cfg['origen_ciudad']),
            'destino' => $this->dane5((string) ($datos['ciudad'] ?? '')),
            'valoracion' => $valor,
            'largo' => (float) ($datos['largo'] ?? $paquete['largo']),
            'ancho' => (float) ($datos['ancho'] ?? $paquete['ancho']),
            'alto' => (float) ($datos['alto'] ?? $paquete['alto']),
            'peso' => $peso,
        ]);

        $url = $this->cotizadorUrl();
        $xml = $this->soapPost($url, $envelope, [
            'SOAPAction' => $url . '#Cotizador_cotizar',
        ]);

        $flete = $this->xmlValor($xml, 'flete_total');

        if ($flete === null) {
            $fault = $this->xmlValor($xml, 'faultstring');

            throw new ShippingException(
                'Coordinadora: no se pudo cotizar. ' . ($fault ?: mb_substr(strip_tags($xml), 0, 300))
            );
        }

        $dias = (int) ($this->xmlValor($xml, 'dias_entrega') ?? 0) ?: null;

        return array_merge($simulada, [
            'cost' => (float) $flete,
            'estimated_days' => $dias ?: $simulada['estimated_days'],
            'breakdown' => array_merge($simulada['breakdown'], [
                'source' => 'api',
                'flete_total' => (float) $flete,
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

        $envelope = $this->envelopeGenerarGuia($cfg, $shipment, [
            'valor_declarado' => (float) ($shipment->order?->total ?? $shipment->cost ?? 0),
            'largo' => (float) ($shipment->payload['largo'] ?? $paquete['largo']),
            'ancho' => (float) ($shipment->payload['ancho'] ?? $paquete['ancho']),
            'alto' => (float) ($shipment->payload['alto'] ?? $paquete['alto']),
            'peso' => max(0.1, (float) ($shipment->weight ?? 0)),
            'ciudad_destino' => (string) $shipment->ciudad,
            'direccion_destino' => (string) $shipment->direccion,
            'telefono_destino' => (string) ($direccion?->telefono ?? ''),
            'nombre_destinatario' => (string) ($shipment->destinatario ?? 'CLIENTE'),
        ]);

        $url = $this->guiasUrl();
        $xml = $this->soapPost($url, $envelope, [
            'SOAPAction' => $url . '#Guias_generarGuia',
        ]);

        $guia = $this->xmlValor($xml, 'codigo_remision');

        if (!$guia) {
            $fault = $this->xmlValor($xml, 'faultstring');

            throw new ShippingException(
                'Coordinadora: no se pudo generar la guÃ­a. ' . ($fault ?: mb_substr(strip_tags($xml), 0, 300))
            );
        }

        $shipment->update([
            'tracking_number' => $guia,
            'status' => 'en_preparacion',
            'estimated_delivery' => now()->addDays($this->estimatedDays())->toDateString(),
            'payload' => array_merge($shipment->payload ?? [], [
                'created' => now()->toDateTimeString(),
                'source' => 'api',
                'id_remision' => $this->xmlValor($xml, 'id_remision'),
            ]),
        ]);

        return [
            'tracking_number' => $guia,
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

        $cfg = $this->configurar();
        $envelope = $this->envelopeRastreo($cfg, $trackingNumber);

        try {
            $url = $this->guiasUrl();
            $xml = $this->soapPost($url, $envelope, [
                'SOAPAction' => $url . '#Guias_rastreoSimple',
            ]);
        } catch (\Throwable $e) {
            return $local;
        }

        $descripcion = (string) ($this->xmlValor($xml, 'descripcion_estado') ?? '');
        $fechaEntrega = $this->xmlValor($xml, 'fecha_entrega');

        $estado = null;
        $texto = mb_strtolower($descripcion);
        if ($fechaEntrega || str_contains($texto, 'entregad')) {
            $estado = 'entregado';
        } elseif (str_contains($texto, 'anulad') || str_contains($texto, 'cancel')) {
            $estado = 'cancelado';
        } elseif (str_contains($texto, 'transit') || str_contains($texto, 'ruta')) {
            $estado = 'en_transito';
        } elseif (str_contains($texto, 'despach') || str_contains($texto, 'recogid')) {
            $estado = 'despachado';
        }

        return array_merge($local, [
            'source' => 'api',
            'status' => $estado ?: $local['status'],
            'remote' => [
                'status' => $estado,
                'raw_status' => $descripcion ?: null,
                'codigo_estado' => $this->xmlValor($xml, 'codigo_estado'),
                'messages' => array_filter([$descripcion]),
                'estimated_delivery' => $fechaEntrega ?: null,
            ],
        ]);
    }

    public function testConnection(): array
    {
        if (!$this->configValida()) {
            return $this->testConnectionIncompleta();
        }

        $cfg = $this->configurar();
        $origen = $this->dane5((string) $cfg['origen_ciudad']);

        $envelope = $this->envelopeCotizar($cfg, [
            'origen' => $origen,
            'destino' => $origen,
            'valoracion' => 10000,
            'largo' => 10,
            'ancho' => 10,
            'alto' => 10,
            'peso' => 1,
        ]);

        try {
            $url = $this->cotizadorUrl();
            $xml = $this->soapPost($url, $envelope, [
                'SOAPAction' => $url . '#Cotizador_cotizar',
            ]);
        } catch (\Throwable $e) {
            return ['success' => false, 'message' => 'Error de conexiÃ³n: ' . $e->getMessage()];
        }

        $flete = $this->xmlValor($xml, 'flete_total');

        if ($flete === null) {
            $fault = $this->xmlValor($xml, 'faultstring');

            return ['success' => false, 'message' => 'Coordinadora: ' . ($fault ?: 'sin respuesta de cotizaciÃ³n')];
        }

        return ['success' => true, 'message' => "ConexiÃ³n exitosa. Flete de prueba: {$flete}"];
    }

    /**
     * CÃ³digo DANE de 5 dÃ­gitos (divipola) a partir de 8 dÃ­gitos o nombre.
     */
    private function dane5(string $ciudad): string
    {
        return substr($this->dane8($ciudad), 0, 5);
    }

    private function cotizadorUrl(): string
    {
        return (string) (config("shipping.providers.{$this->name()}.cotizador_url")
            ?: 'https://sandbox.coordinadora.com/ags/1.4/server.php');
    }

    private function guiasUrl(): string
    {
        return (string) (config("shipping.providers.{$this->name()}.guias_url")
            ?: 'https://sandboxbe.coordinadora.com/agw/ws/guias/1.4/server.php');
    }

    private function guiasNs(): string
    {
        return (string) (config("shipping.providers.{$this->name()}.guias_namespace")
            ?: 'https://sandboxbe.coordinadora.com/agw/ws/guias/1.4/server.php');
    }

    private function envelopeCotizar(array $cfg, array $datos): string
    {
        $e = fn ($valor) => htmlspecialchars((string) $valor, ENT_XML1 | ENT_QUOTES, 'UTF-8');
        $ns = $e($this->cotizadorUrl());

        return <<<XML
<soap:Envelope xmlns:soap="http://schemas.xmlsoap.org/soap/envelope/">
 <soap:Body><Cotizador_cotizar xmlns="{$ns}"><p>
  <nit>{$e(($cfg['nit'] ?? '') ?: $cfg['cuenta'])}</nit>
  <div>{$e($cfg['div'] ?? '00')}</div>
  <cuenta>{$e($cfg['cuenta'])}</cuenta>
  <producto>{$e($cfg['producto'] ?? 1)}</producto>
  <origen>{$e($datos['origen'])}</origen>
  <destino>{$e($datos['destino'])}</destino>
  <valoracion>{$e($datos['valoracion'])}</valoracion>
  <nivel_servicio><item>{$e($cfg['nivel_servicio'] ?? 1)}</item></nivel_servicio>
  <detalle><item>
   <ubl>1</ubl><alto>{$e($datos['alto'])}</alto><ancho>{$e($datos['ancho'])}</ancho>
   <largo>{$e($datos['largo'])}</largo><peso>{$e($datos['peso'])}</peso><unidades>1</unidades>
  </item></detalle>
  <apikey>{$e($cfg['api_key'])}</apikey>
  <clave>{$e($cfg['clave'])}</clave>
 </p></Cotizador_cotizar></soap:Body>
</soap:Envelope>
XML;
    }

    private function envelopeGenerarGuia(array $cfg, Shipment $shipment, array $datos): string
    {
        $e = fn ($valor) => htmlspecialchars((string) $valor, ENT_XML1 | ENT_QUOTES, 'UTF-8');
        $ns = $e($this->guiasNs());
        $usuario = ($cfg['usuario'] ?? '') ?: ($cfg['cuenta'] ?? '');

        return <<<XML
<soap:Envelope xmlns:soap="http://schemas.xmlsoap.org/soap/envelope/"
 xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance"
 xmlns:enc="http://schemas.xmlsoap.org/soap/encoding/"
 xmlns:ns="{$ns}"
 xmlns:xsd="http://www.w3.org/2001/XMLSchema">
 <soap:Body><ns:Guias_generarGuia><p xsi:type="ns:Agw_typeGenerarGuiaIn">
  <fecha>{$e(now()->toDateString())}</fecha>
  <id_cliente>{$e((int) $cfg['cuenta'])}</id_cliente>
  <nombre_remitente>{$e($cfg['origen_nombre'])}</nombre_remitente>
  <direccion_remitente>{$e($cfg['origen_direccion'])}</direccion_remitente>
  <telefono_remitente>{$e($cfg['origen_telefono'])}</telefono_remitente>
  <ciudad_remitente>{$e($cfg['origen_ciudad'])}</ciudad_remitente>
  <nombre_destinatario>{$e($datos['nombre_destinatario'])}</nombre_destinatario>
  <direccion_destinatario>{$e($datos['direccion_destino'])}</direccion_destinatario>
  <ciudad_destinatario>{$e($datos['ciudad_destino'])}</ciudad_destinatario>
  <telefono_destinatario>{$e($datos['telefono_destino'])}</telefono_destinatario>
  <valor_declarado>{$e($datos['valor_declarado'])}</valor_declarado>
  <codigo_cuenta>{$e((int) $cfg['cuenta'])}</codigo_cuenta>
  <codigo_producto>{$e($cfg['producto'] ?? 1)}</codigo_producto>
  <nivel_servicio>{$e($cfg['nivel_servicio'] ?? 1)}</nivel_servicio>
  <contenido>PAQUETE</contenido>
  <detalle xsi:type="enc:Array" enc:arrayType="ns:Agw_typeGuiaDetalle[]"><item xsi:type="ns:Agw_typeGuiaDetalle">
   <ubl>1</ubl><alto>{$e($datos['alto'])}</alto><ancho>{$e($datos['ancho'])}</ancho>
   <largo>{$e($datos['largo'])}</largo><peso>{$e($datos['peso'])}</peso><unidades>1</unidades>
  </item></detalle>
  <usuario>{$e($usuario)}</usuario>
  <clave>{$e($cfg['clave'])}</clave>
 </p></ns:Guias_generarGuia></soap:Body>
</soap:Envelope>
XML;
    }

    private function envelopeRastreo(array $cfg, string $tracking): string
    {
        $e = fn ($valor) => htmlspecialchars((string) $valor, ENT_XML1 | ENT_QUOTES, 'UTF-8');
        $ns = $e($this->guiasNs());
        $usuario = ($cfg['usuario'] ?? '') ?: ($cfg['cuenta'] ?? '');

        return <<<XML
<soap:Envelope xmlns:soap="http://schemas.xmlsoap.org/soap/envelope/"
 xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance"
 xmlns:enc="http://schemas.xmlsoap.org/soap/encoding/"
 xmlns:ns="{$ns}"
 xmlns:xsd="http://www.w3.org/2001/XMLSchema">
 <soap:Body><ns:Guias_rastreoSimple><p xsi:type="ns:Agw_typeRastreoSimpleIn">
  <codigos_remision xsi:type="enc:Array" enc:arrayType="xsd:string[]"><item>{$e($tracking)}</item></codigos_remision>
  <usuario>{$e($usuario)}</usuario>
  <clave>{$e($cfg['clave'])}</clave>
 </p></ns:Guias_rastreoSimple></soap:Body>
</soap:Envelope>
XML;
    }
}
