<?php

namespace App\Http\Controllers;

use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Throwable;

class GeoController extends Controller
{
    /**
     * GET /v1/geo/sugerencias?q=&pais=
     *
     * Autocompletado híbrido: dataset local de Colombia y, si hay pocas
     * coincidencias, proxy a Geoapify con la clave del servidor.
     */
    public function sugerencias(Request $request): JsonResponse
    {
        $datos = $request->validate([
            'q' => ['required', 'string', 'min:3', 'max:120'],
            'pais' => ['sometimes', 'string', 'max:60'],
        ]);

        $q = trim($datos['q']);
        $pais = $datos['pais'] ?? 'Colombia';
        $esColombia = in_array(mb_strtolower($pais), ['colombia', 'co'], true);

        $clave = 'geo:sugerencias:'.md5(mb_strtolower($pais).'|'.mb_strtolower($q));
        $resultado = Cache::remember(
            $clave,
            now()->addMinutes((int) config('geo.cache_minutes', 30)),
            fn () => $this->buscar($q, $esColombia)
        );

        return ApiResponse::success($resultado);
    }

    private function buscar(string $q, bool $esColombia): array
    {
        $locales = $esColombia ? $this->buscarLocal($q) : [];
        $geos = [];

        if (count($locales) < 4) {
            $geos = $this->buscarGeoapify($q, $esColombia);
        }

        $sugerencias = $this->fusionar($locales, $geos);

        return [
            'query' => $q,
            'fuente' => $this->resolverFuente($locales, $geos),
            'suggestions' => $sugerencias,
        ];
    }

    private function buscarLocal(string $q): array
    {
        $consulta = $this->normalizar($q);
        $coincidencias = [];

        foreach (config('geo.ciudades', []) as $ciudad) {
            $nombre = $this->normalizar($ciudad['nombre']);
            $departamento = $this->normalizar($ciudad['departamento']);

            $prioridad = null;
            if (str_starts_with($nombre, $consulta)) {
                $prioridad = 0;
            } elseif (str_contains($nombre, $consulta)) {
                $prioridad = 1;
            } elseif (str_contains($departamento, $consulta)) {
                $prioridad = 2;
            }

            if ($prioridad === null) {
                continue;
            }

            $coincidencias[] = [
                'prioridad' => $prioridad,
                'sugerencia' => [
                    'label' => $ciudad['nombre'].', '.$ciudad['departamento'],
                    'ciudad' => $ciudad['nombre'],
                    'departamento' => $ciudad['departamento'],
                    'direccion' => null,
                    'codigo_postal' => $ciudad['postal'] ?? null,
                    'codigo_dane' => $ciudad['codigo'] ?? null,
                    'fuente' => 'local',
                ],
            ];
        }

        usort($coincidencias, fn (array $a, array $b) => $a['prioridad'] <=> $b['prioridad']);

        return array_slice(array_column($coincidencias, 'sugerencia'), 0, (int) config('geo.local_limit', 6));
    }

    private function buscarGeoapify(string $q, bool $esColombia): array
    {
        $apiKey = config('geo.geoapify_key');
        if (!$apiKey) {
            return [];
        }

        $params = [
            'text' => $q,
            'lang' => 'es',
            'limit' => (int) config('geo.geo_limit', 6),
            'apiKey' => $apiKey,
        ];
        if ($esColombia) {
            $params['filter'] = 'countrycode:co';
        }

        try {
            $respuesta = Http::timeout((int) config('geo.timeout', 4))
                ->get(config('geo.geoapify_url'), $params);
        } catch (Throwable $e) {
            report($e);
            return [];
        }

        if (!$respuesta->ok()) {
            return [];
        }

        $sugerencias = [];
        foreach ($respuesta->json('features', []) as $feature) {
            $propiedades = $feature['properties'] ?? [];
            $etiqueta = $propiedades['formatted'] ?? null;
            if (!$etiqueta) {
                continue;
            }

            $direccion = trim(
                ($propiedades['street'] ?? '').' '.($propiedades['housenumber'] ?? '')
            );

            $sugerencias[] = [
                'label' => $etiqueta,
                'ciudad' => $propiedades['city'] ?? null,
                'departamento' => $propiedades['state'] ?? null,
                'direccion' => $direccion !== '' ? $direccion : null,
                'codigo_postal' => $propiedades['postcode'] ?? null,
                'codigo_dane' => null,
                'fuente' => 'geoapify',
            ];
        }

        return $sugerencias;
    }

    private function fusionar(array $locales, array $geos): array
    {
        $resultado = [];
        $vistos = [];

        foreach (array_merge($locales, $geos) as $sugerencia) {
            $etiqueta = $this->normalizar((string) $sugerencia['label']);
            if (isset($vistos[$etiqueta])) {
                continue;
            }
            $vistos[$etiqueta] = true;
            $resultado[] = $sugerencia;

            if (count($resultado) >= 8) {
                break;
            }
        }

        return $resultado;
    }

    private function resolverFuente(array $locales, array $geos): string
    {
        if ($locales && $geos) {
            return 'mixto';
        }
        if ($locales) {
            return 'local';
        }
        if ($geos) {
            return 'geoapify';
        }

        return 'none';
    }

    private function normalizar(string $texto): string
    {
        return strtr(mb_strtolower(trim($texto)), [
            'á' => 'a',
            'é' => 'e',
            'í' => 'i',
            'ó' => 'o',
            'ú' => 'u',
            'ü' => 'u',
            'ñ' => 'n',
        ]);
    }
}
