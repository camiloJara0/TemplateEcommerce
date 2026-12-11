<?php

namespace App\Services\Shipping;

use App\Models\Shipment;
use App\Services\Shipping\Concerns\UsaSoap;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

class ServientregaProvider extends BaseStubProvider
{
    use UsaSoap;

    private const SOAP_ACTION_CREAR = '"http://tempuri.org/CrearEnvioExterno"';

    public function name(): string
    {
        return 'servientrega';
    }

    public function credencialesRequeridas(): array
    {
        return ['username', 'password', 'origen_pais', 'origen_ciudad'];
    }

    private function baseUrl(): string
    {
        return rtrim((string) (config("shipping.providers.{$this->name()}.base_url") ?: 'https://mobile.servientrega.com/ApiIngresoCLientes'), '/');
    }

    public function cotizar(array $datos): array
    {
        if (!$this->configValida()) {
            return parent::cotizar($datos);
        }

        $simulada = parent::cotizar($datos);
        $cfg = $this->configurar();

        $origen = $this->resolverCiudad((string) $cfg['origen_ciudad']);
        $destino = $this->resolverCiudad((string) ($datos['ciudad'] ?? ''));
        $paquete = $this->paqueteDefault();

        $largo = max(1, (int) round((float) ($datos['largo'] ?? $paquete['largo'])));
        $alto = max(1, (int) round((float) ($datos['alto'] ?? $paquete['alto'])));
        $ancho = max(1, (int) round((float) ($datos['ancho'] ?? $paquete['ancho'])));
        $peso = max(1, (int) ceil($this->pesoCobrable($datos)));
        $valor = max(0, (int) round((float) ($datos['valor_declarado'] ?? 0)));
        $idProducto = (int) ($cfg['id_producto'] ?? 1);

        $url = $this->baseUrl() . sprintf(
            '/api/Cotizador/Tarifas/%d/%d/%d/%d/%d/%d/%d/%d/es',
            $origen,
            $destino,
            $largo,
            $alto,
            $ancho,
            $peso,
            $valor,
            $idProducto
        );

        try {
            $respuesta = Http::timeout(20)->get($url);
        } catch (\Throwable $e) {
            throw new ShippingException('Servientrega: ' . $e->getMessage());
        }

        if ($respuesta->failed()) {
            throw new ShippingException("Servientrega: la API respondió HTTP {$respuesta->status()}");
        }

        $body = $respuesta->json();

        if ((int) ($body['Code'] ?? 0) !== 1) {
            throw new ShippingException('Servientrega: ' . ($body['Message'] ?? 'no se pudo cotizar'));
        }

        $tarifa = $body['Results'][0][0] ?? null;

        if (!is_array($tarifa)) {
            throw new ShippingException('Servientrega: la API no devolvió tarifas');
        }

        $cost = (float) ($tarifa['tarifa'] ?? 0);
        $dias = (int) ($tarifa['diasComerciales'] ?? 0) ?: null;

        return array_merge($simulada, [
            'cost' => $cost,
            'estimated_days' => $dias ?: $simulada['estimated_days'],
            'breakdown' => array_merge($simulada['breakdown'], [
                'source' => 'api',
                'servicio' => $tarifa['nombreTiempoEntrega'] ?? null,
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

        $peso = max(0.1, (float) ($shipment->weight ?? 0));
        $valorDeclarado = (float) ($shipment->order?->total ?? $shipment->cost ?? 0);
        $largo = (int) ($shipment->payload['largo'] ?? $paquete['largo']);
        $alto = (int) ($shipment->payload['alto'] ?? $paquete['alto']);
        $ancho = (int) ($shipment->payload['ancho'] ?? $paquete['ancho']);

        $envelope = $this->envelopeCrearGuia($cfg, $shipment, [
            'peso' => $peso,
            'valor_declarado' => $valorDeclarado,
            'flete' => (float) ($shipment->cost ?? 0),
            'largo' => $largo,
            'alto' => $alto,
            'ancho' => $ancho,
            'ciudad_destino' => (string) $shipment->ciudad,
            'direccion_destino' => (string) $shipment->direccion,
            'codigo_postal' => (string) ($shipment->codigo_postal ?? ''),
            'contacto' => (string) ($shipment->destinatario ?? ''),
            'telefono_destino' => (string) ($direccion?->telefono ?? ''),
            'correo' => (string) ($shipment->order?->user?->email ?? ''),
            'pais_destino' => (int) ($cfg['origen_pais'] ?? 1),
        ]);

        $soapUrl = (string) ($cfg['soap_url'] ?? 'http://web.servientrega.com:8081/GeneracionGuias.asmx');
        $xml = $this->soapPost($soapUrl, $envelope, ['SOAPAction' => self::SOAP_ACTION_CREAR]);

        $resultado = $this->xmlValor($xml, 'CrearEnvioExternoResult');
        $guia = $this->xmlValor($xml, 'string') ?: $this->xmlValor($xml, 'Num_Guia');

        if (strtolower((string) $resultado) !== 'true' || !$guia) {
            $fault = $this->xmlValor($xml, 'faultstring');

            throw new ShippingException(
                'Servientrega: no se pudo crear la guía. ' . ($fault ?: mb_substr(strip_tags($xml), 0, 300))
            );
        }

        $shipment->update([
            'tracking_number' => $guia,
            'status' => 'en_preparacion',
            'estimated_delivery' => now()->addDays($this->estimatedDays())->toDateString(),
            'payload' => array_merge($shipment->payload ?? [], [
                'created' => now()->toDateTimeString(),
                'source' => 'api',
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
        $url = $this->baseUrl() . '/api/Cotizador/ValorFuncion/' . rawurlencode($trackingNumber) . '/es';

        try {
            $respuesta = Http::timeout(15)->get($url);
        } catch (\Throwable $e) {
            return $local;
        }

        if ($respuesta->failed()) {
            return $local;
        }

        $body = $respuesta->json();

        if ((int) ($body['Code'] ?? 0) !== 1) {
            return $local;
        }

        $mensajes = is_array($body['Results'] ?? null) ? $body['Results'] : [];
        $texto = mb_strtolower(implode(' ', array_map('strval', $mensajes)));

        $estado = null;
        if (str_contains($texto, 'entregad')) {
            $estado = 'entregado';
        } elseif (str_contains($texto, 'anulad') || str_contains($texto, 'cancelad')) {
            $estado = 'cancelado';
        }

        return array_merge($local, [
            'source' => 'api',
            'status' => $estado ?: $local['status'],
            'remote' => [
                'status' => $estado,
                'raw_status' => $mensajes,
                'messages' => $mensajes,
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
            $origen = $this->resolverCiudad((string) $cfg['origen_ciudad']);
            $url = $this->baseUrl() . sprintf(
                '/api/Cotizador/Tarifas/%d/%d/10/10/10/1/1000/%d/es',
                $origen,
                $origen,
                (int) ($cfg['id_producto'] ?? 1)
            );
            $respuesta = Http::timeout(15)->get($url);
        } catch (\Throwable $e) {
            return ['success' => false, 'message' => 'Error de conexión: ' . $e->getMessage()];
        }

        if ($respuesta->failed()) {
            return ['success' => false, 'message' => "Servientrega respondió HTTP {$respuesta->status()}"];
        }

        $body = $respuesta->json();

        if ((int) ($body['Code'] ?? 0) !== 1) {
            return ['success' => false, 'message' => 'Servientrega: ' . ($body['Message'] ?? 'error al cotizar')];
        }

        $tarifa = $body['Results'][0][0]['tarifa'] ?? '?';

        return ['success' => true, 'message' => "Conexión exitosa. Tarifa de prueba: {$tarifa}"];
    }

    /**
     * ID de ciudad Servientrega: numérico directo o resuelto por nombre
     * contra el catálogo /api/Cotizador/CiudadesOrigen.
     */
    private function resolverCiudad(string $valor): int
    {
        $valor = trim($valor);

        if ($valor === '') {
            throw new ShippingException('Servientrega: falta la ciudad de origen (origen_ciudad)');
        }

        if (ctype_digit($valor)) {
            return (int) $valor;
        }

        $catalogo = $this->catalogoCiudades();
        $clave = $this->normalizar($valor);

        if (!isset($catalogo[$clave])) {
            throw new ShippingException("Servientrega: la ciudad '{$valor}' no está en su catálogo de origen");
        }

        return $catalogo[$clave];
    }

    /**
     * @return array<string, int> nombre normalizado => Id
     */
    private function catalogoCiudades(): array
    {
        $cfg = $this->configurar();
        $pais = (int) ($cfg['origen_pais'] ?? 1);
        $idProducto = (int) ($cfg['id_producto'] ?? 1);
        $baseUrl = $this->baseUrl();

        return Cache::remember(
            "servientrega_ciudades_{$pais}_{$idProducto}",
            now()->addDay(),
            function () use ($baseUrl, $pais, $idProducto) {
                $url = "{$baseUrl}/api/Cotizador/CiudadesOrigen/{$pais}/{$idProducto}/es";

                try {
                    $respuesta = Http::timeout(20)->get($url);
                } catch (\Throwable $e) {
                    throw new ShippingException('Servientrega: ' . $e->getMessage());
                }

                if ($respuesta->failed()) {
                    throw new ShippingException("Servientrega: catálogo de ciudades HTTP {$respuesta->status()}");
                }

                $mapa = [];
                foreach ((array) $respuesta->json() as $ciudad) {
                    if (isset($ciudad['Id'], $ciudad['Nombre'])) {
                        $mapa[$this->normalizar((string) $ciudad['Nombre'])] = (int) $ciudad['Id'];
                    }
                }

                return $mapa;
            }
        );
    }

    /**
     * @return string
     */
    private function envelopeCrearGuia(array $cfg, Shipment $shipment, array $datos): string
    {
        $e = fn ($valor) => htmlspecialchars((string) $valor, ENT_XML1 | ENT_QUOTES, 'UTF-8');
        $guidCeros = '00000000-0000-0000-0000-000000000000';

        return <<<XML
<soap:Envelope xmlns:soap="http://schemas.xmlsoap.org/soap/envelope/" xmlns="http://tempuri.org/">
 <soap:Header><AuthHeader>
  <login>{$e($cfg['username'])}</login>
  <pwd>{$e($cfg['password'])}</pwd>
  <Id_CodFacturacion>{$e($cfg['username'])}</Id_CodFacturacion>
  <Nombre_Cargue>SHOP</Nombre_Cargue>
 </AuthHeader></soap:Header>
 <soap:Body><CrearEnvioExterno>
  <envios><CargueMasivoExternoDTO><objEnvios><EnviosExterno>
   <Num_Guia>0</Num_Guia><Num_Sobreporte>0</Num_Sobreporte><Num_Piezas>1</Num_Piezas>
   <Des_TipoTrayecto>1</Des_TipoTrayecto>
   <Ide_Producto>{$e((int) ($cfg['id_producto'] ?? 1))}</Ide_Producto>
   <Ide_Destinatarios>{$guidCeros}</Ide_Destinatarios>
   <Ide_Manifiesto>{$guidCeros}</Ide_Manifiesto>
   <Des_FormaPago>1</Des_FormaPago><Des_MedioTransporte>1</Des_MedioTransporte>
   <Num_PesoTotal>{$e($datos['peso'])}</Num_PesoTotal>
   <Num_ValorDeclaradoTotal>{$e($datos['valor_declarado'])}</Num_ValorDeclaradoTotal>
   <Num_VolumenTotal>{$e(round(($datos['largo'] * $datos['alto'] * $datos['ancho']) / 1000000, 4))}</Num_VolumenTotal>
   <Num_BolsaSeguridad>0</Num_BolsaSeguridad><Num_Precinto>0</Num_Precinto>
   <Des_TipoDuracionTrayecto>1</Des_TipoDuracionTrayecto>
   <Num_ValorLiquidado>0</Num_ValorLiquidado><Des_TipoGuia>1</Des_TipoGuia>
   <Num_VlrSobreflete>0</Num_VlrSobreflete><Num_VlrFlete>{$e($datos['flete'])}</Num_VlrFlete>
   <Num_Descuento>0</Num_Descuento>
   <idePaisOrigen>{$e((int) ($cfg['origen_pais'] ?? 1))}</idePaisOrigen>
   <idePaisDestino>{$e($datos['pais_destino'])}</idePaisDestino>
   <Num_PesoFacturado>{$e($datos['peso'])}</Num_PesoFacturado>
   <Est_CanalMayorista>false</Est_CanalMayorista>
   <Num_Alto>{$e($datos['alto'])}</Num_Alto><Num_Ancho>{$e($datos['ancho'])}</Num_Ancho>
   <Num_Largo>{$e($datos['largo'])}</Num_Largo>
   <Gen_Cajaporte>false</Gen_Cajaporte><Gen_Sobreporte>false</Gen_Sobreporte>
   <Est_EnviarCorreo>false</Est_EnviarCorreo>
   <Des_Ciudad>{$e($datos['ciudad_destino'])}</Des_Ciudad>
   <Des_Direccion>{$e($datos['direccion_destino'])}</Des_Direccion>
   <Des_codigopostal>{$e($datos['codigo_postal'])}</Des_codigopostal>
   <Nom_Contacto>{$e($datos['contacto'])}</Nom_Contacto>
   <Des_Telefono>{$e($datos['telefono_destino'])}</Des_Telefono>
   <Des_CorreoElectronico>{$e($datos['correo'])}</Des_CorreoElectronico>
   <Des_DiceContener>PAQUETE</Des_DiceContener>
   <Des_CiudadOrigen>{$e($cfg['origen_ciudad'])}</Des_CiudadOrigen>
   <Des_DireccionRemitente>{$e($cfg['origen_direccion'] ?? '')}</Des_DireccionRemitente>
   <Nom_Remitente>{$e($cfg['username'])}</Nom_Remitente>
   <Num_TelefonoRemitente>{$e($cfg['origen_telefono'] ?? '')}</Num_TelefonoRemitente>
  </EnviosExterno></objEnvios></CargueMasivoExternoDTO></envios><arrayGuias />
 </CrearEnvioExterno></soap:Body>
</soap:Envelope>
XML;
    }
}
