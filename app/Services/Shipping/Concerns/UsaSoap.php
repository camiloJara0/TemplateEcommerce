<?php

namespace App\Services\Shipping\Concerns;

use App\Services\Shipping\ShippingException;
use Illuminate\Support\Facades\Http;

/**
 * Helpers para consumir servicios SOAP con HTTP simple (Http facade), de modo
 * que las pruebas puedan usar Http::fake sin SoapClient.
 */
trait UsaSoap
{
    /**
     * POST de envelope SOAP. Lanza ShippingException ante fallos HTTP/conexión.
     *
     * @param array<string, string> $headers Headers extra (p. ej. SOAPAction).
     */
    protected function soapPost(string $url, string $envelope, array $headers = []): string
    {
        try {
            $respuesta = Http::timeout(30)
                ->withHeaders(array_merge([
                    'Content-Type' => 'text/xml; charset=utf-8',
                    'Accept' => 'text/xml',
                ], $headers))
                ->withBody($envelope, 'text/xml')
                ->post($url);
        } catch (ShippingException $e) {
            throw $e;
        } catch (\Throwable $e) {
            throw new ShippingException('Error de conexión con el transportista: ' . $e->getMessage());
        }

        if ($respuesta->failed()) {
            throw new ShippingException(
                "El transportista respondió HTTP {$respuesta->status()}: "
                . mb_substr(strip_tags($respuesta->body()), 0, 300)
            );
        }

        return $respuesta->body();
    }

    /**
     * Elementos XML por nombre local (independiente del namespace).
     *
     * @return array<int, \SimpleXMLElement>
     */
    protected function xmlElementos(string $xml, string $nombreLocal): array
    {
        $anteriores = libxml_use_internal_errors(true);
        $documento = simplexml_load_string($xml);
        libxml_clear_errors();
        libxml_use_internal_errors($anteriores);

        if ($documento === false) {
            throw new ShippingException('Respuesta XML inválida del transportista');
        }

        $elementos = $documento->xpath('//*[local-name()="' . $nombreLocal . '"]');

        return is_array($elementos) ? $elementos : [];
    }

    /**
     * Primer valor no vacío de un elemento XML por nombre local.
     */
    protected function xmlValor(string $xml, string $nombreLocal): ?string
    {
        foreach ($this->xmlElementos($xml, $nombreLocal) as $elemento) {
            $valor = trim((string) $elemento);

            if ($valor !== '') {
                return $valor;
            }
        }

        return null;
    }
}
