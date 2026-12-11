<?php

namespace App\Services\Shipping;

abstract class AbstractShippingProvider implements ShippingProvider
{
    public function configurar(): array
    {
        return config("shipping.providers.{$this->name()}", []);
    }

    abstract public function credencialesRequeridas(): array;

    protected function configValida(): bool
    {
        foreach ($this->credencialesRequeridas() as $clave) {
            if (empty($this->configurar()[$clave] ?? null)) {
                return false;
            }
        }

        return true;
    }

    protected function requireConfig(): void
    {
        if (!$this->configValida()) {
            throw new ShippingException(
                "El proveedor de envío '{$this->name()}' no está configurado. Revisa las credenciales en Admin → Envíos → Proveedores."
            );
        }
    }

    /**
     * Campos requeridos sin valor en la config actual.
     *
     * @return array<int, string>
     */
    protected function camposFaltantes(): array
    {
        $faltantes = [];

        foreach ($this->credencialesRequeridas() as $clave) {
            if (empty($this->configurar()[$clave] ?? null)) {
                $faltantes[] = $clave;
            }
        }

        return $faltantes;
    }

    protected function testConnectionIncompleta(): array
    {
        $faltantes = $this->camposFaltantes();

        return [
            'success' => false,
            'message' => $faltantes
                ? 'Faltan credenciales: ' . implode(', ', $faltantes)
                : 'Credenciales no configuradas',
        ];
    }

    /**
     * Dimensiones por defecto (cm) para APIs que las exigen.
     *
     * @return array{largo: int, ancho: int, alto: int}
     */
    protected function paqueteDefault(): array
    {
        $paquete = config('shipping.default_package', []);

        return [
            'largo' => (int) ($paquete['largo'] ?? 20),
            'ancho' => (int) ($paquete['ancho'] ?? 15),
            'alto' => (int) ($paquete['alto'] ?? 10),
        ];
    }

    /**
     * Código ISO-3166 alpha-2 del país a partir del nombre libre.
     */
    protected function isoPais(?string $pais): string
    {
        $normalizado = $this->normalizar($pais ?? '');

        $mapa = [
            'colombia' => 'CO', 'co' => 'CO',
            'venezuela' => 'VE', 'ecuador' => 'EC', 'peru' => 'PE',
            'panama' => 'PA', 'mexico' => 'MX', 'chile' => 'CL',
            'argentina' => 'AR', 'brasil' => 'BR', 'bras' => 'BR',
            'estadosunidos' => 'US', 'usa' => 'US', 'espana' => 'ES',
        ];

        if (isset($mapa[$normalizado])) {
            return $mapa[$normalizado];
        }

        if (strlen($normalizado) === 2) {
            return strtoupper($normalizado);
        }

        throw new ShippingException("País no reconocido para envíos: '" . ($pais ?: '') . "'");
    }

    /**
     * Código DANE de 8 dígitos de una ciudad (numérico directo o por nombre
     * contra config('shipping.dane_cities')).
     */
    protected function dane8(string $ciudad): string
    {
        $valor = trim($ciudad);

        if (ctype_digit($valor)) {
            if (strlen($valor) >= 8) {
                return substr($valor, 0, 8);
            }
            if (strlen($valor) === 5) {
                return $valor . '000';
            }
        }

        $mapa = [];
        foreach (config('shipping.dane_cities', []) as $nombre => $codigo) {
            $mapa[$this->normalizar((string) $nombre)] = (string) $codigo;
        }

        $clave = $this->normalizar($valor);

        if (isset($mapa[$clave])) {
            return $mapa[$clave];
        }

        throw new ShippingException(
            "La ciudad '{$ciudad}' no tiene código DANE. Usa el código numérico o agrégala en config/shipping.php (dane_cities)."
        );
    }

    /**
     * Normaliza un texto para comparar nombres de ciudades/países.
     */
    protected function normalizar(string $texto): string
    {
        $reemplazos = [
            'á' => 'a', 'é' => 'e', 'í' => 'i', 'ó' => 'o', 'ú' => 'u',
            'ñ' => 'n', 'ü' => 'u', 'à' => 'a', 'è' => 'e', 'ì' => 'i',
            'ò' => 'o', 'ù' => 'u',
        ];

        $texto = strtr(mb_strtolower($texto), $reemplazos);

        return preg_replace('/[^a-z0-9]/', '', $texto) ?? '';
    }

    /**
     * Probar conexión con la API del transportista.
     *
     * @return array{success: bool, message: string}
     */
    public function testConnection(): array
    {
        if (!$this->configValida()) {
            return $this->testConnectionIncompleta();
        }

        return [
            'success' => true,
            'message' => 'Credenciales configuradas',
        ];
    }
}
