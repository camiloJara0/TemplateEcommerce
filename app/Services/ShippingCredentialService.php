<?php

namespace App\Services;

use App\Models\Setting;
use App\Services\Shipping\ShippingException;
use App\Services\Shipping\ShippingProvider;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Log;

class ShippingCredentialService
{
    private const GROUP = 'envios';

    /**
     * Guardar credenciales encriptadas de un transportista.
     */
    public function guardar(string $provider, array $credentials): void
    {
        $encrypted = [];
        foreach ($credentials as $key => $value) {
            if ($value === null || $value === '') {
                $encrypted[$key] = '';
                continue;
            }
            $encrypted[$key] = Crypt::encryptString((string) $value);
        }

        Setting::establecer(
            "shipping_{$provider}_credentials",
            $encrypted,
            self::GROUP
        );

        // Actualizar config runtime
        foreach ($credentials as $key => $value) {
            if ($value !== null && $value !== '') {
                config(["shipping.providers.{$provider}.{$key}" => $value]);
            }
        }
    }

    /**
     * Obtener credenciales desencriptadas de un transportista.
     */
    public function obtener(string $provider): array
    {
        $raw = Setting::obtener("shipping_{$provider}_credentials");

        if (!$raw) {
            return $this->credencialesDefault($provider);
        }

        $decoded = is_string($raw) ? json_decode($raw, true) : $raw;

        if (!is_array($decoded)) {
            return $this->credencialesDefault($provider);
        }

        $decrypted = [];
        foreach ($decoded as $key => $encryptedValue) {
            if ($encryptedValue === null || $encryptedValue === '') {
                $decrypted[$key] = '';
                continue;
            }
            try {
                $decrypted[$key] = Crypt::decryptString((string) $encryptedValue);
            } catch (\Throwable $e) {
                Log::warning("Error desencriptando credencial envío {$provider}.{$key}", [
                    'error' => $e->getMessage(),
                ]);
                $decrypted[$key] = '';
            }
        }

        return $decrypted;
    }

    /**
     * Obtener todas las credenciales de todos los transportistas.
     */
    public function obtenerTodas(): array
    {
        $result = [];

        foreach (array_keys($this->classMap()) as $provider) {
            $result[$provider] = $this->obtener($provider);
        }

        return $result;
    }

    /**
     * Verificar si un transportista tiene credenciales configuradas.
     */
    public function estaConfigurado(string $provider): bool
    {
        $creds = $this->obtener($provider);

        return !empty(array_filter($creds));
    }

    /**
     * Eliminar credenciales de un transportista.
     */
    public function eliminar(string $provider): void
    {
        $setting = Setting::where('key', "shipping_{$provider}_credentials")
            ->where('group', self::GROUP)
            ->first();

        if ($setting) {
            $setting->delete();
        }

        // Dejar la config runtime sin credenciales (en el siguiente request
        // config() se reconstruye desde el archivo .env/config)
        foreach (array_keys($this->credencialesDefault($provider)) as $key) {
            config(["shipping.providers.{$provider}.{$key}" => null]);
        }
    }

    /**
     * Probar conexión de un transportista con su API.
     */
    public function probarConexion(string $provider): array
    {
        $class = $this->classMap()[$provider] ?? null;

        if (!$class || !class_exists($class)) {
            return [
                'success' => false,
                'message' => "Transportista '{$provider}' no soportado",
            ];
        }

        // Asegurar que la config runtime tenga las credenciales actualizadas
        $creds = $this->obtener($provider);
        foreach ($creds as $key => $value) {
            if ($value !== null && $value !== '') {
                config(["shipping.providers.{$provider}.{$key}" => $value]);
            }
        }

        $instance = app($class);

        if (!$instance instanceof ShippingProvider) {
            return [
                'success' => false,
                'message' => "Clase '{$class}' no implementa ShippingProvider",
            ];
        }

        if (method_exists($instance, 'testConnection')) {
            try {
                return $instance->testConnection();
            } catch (\Throwable $e) {
                Log::error("Error probando conexión envíos {$provider}", [
                    'error' => $e->getMessage(),
                ]);
                return [
                    'success' => false,
                    'message' => 'Error al probar conexión: ' . $e->getMessage(),
                ];
            }
        }

        // Fallback: verificar que las credenciales no estén vacías
        return [
            'success' => $this->estaConfigurado($provider),
            'message' => $this->estaConfigurado($provider)
                ? 'Credenciales configuradas (sin prueba de API)'
                : 'Credenciales no configuradas',
        ];
    }

    /**
     * Cargar credenciales de la DB al config runtime.
     * Llamar al iniciar la app.
     */
    public function cargarEnConfig(): void
    {
        foreach (array_keys($this->classMap()) as $provider) {
            $creds = $this->obtener($provider);
            foreach ($creds as $key => $value) {
                if ($value !== null && $value !== '') {
                    config(["shipping.providers.{$provider}.{$key}" => $value]);
                }
            }
        }

        // Cargar carrier activo
        $default = Setting::obtener('shipping_default_provider');
        if ($default && isset($this->classMap()[$default])) {
            config(['shipping.default' => $default]);
        }
    }

    private function classMap(): array
    {
        return config('shipping.class_map', []);
    }

    /**
     * Defaults = valores actuales de config (env o valores por defecto del
     * archivo de configuración); permite que un proveedor configurado por
     * .env aparezca como "configurado" aunque no tenga nada en la BD.
     */
    private function credencialesDefault(string $provider): array
    {
        return config("shipping.providers.{$provider}", []);
    }
}
