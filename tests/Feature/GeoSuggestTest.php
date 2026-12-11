<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

class GeoSuggestTest extends TestCase
{
    use RefreshDatabase;

    public function test_rechaza_consultas_cortas(): void
    {
        $this->getJson('/api/v1/geo/sugerencias?q=bo')
            ->assertStatus(422);
    }

    public function test_ruta_declara_throttle_30(): void
    {
        $ruta = collect(Route::getRoutes())->firstWhere('uri', 'api/v1/geo/sugerencias');

        $this->assertNotNull($ruta);
        $this->assertContains('throttle:30,1', $ruta->gatherMiddleware());
    }

    public function test_coincidencia_local_no_llama_a_geoapify(): void
    {
        Http::fake();

        $respuesta = $this->getJson('/api/v1/geo/sugerencias?q=bog')
            ->assertStatus(200);

        $this->assertSame('local', $respuesta->json('data.fuente'));
        $etiquetas = implode(' ', array_column($respuesta->json('data.suggestions'), 'label'));
        $this->assertStringContainsString('Bogotá', $etiquetas);
        Http::assertNothingSent();
    }

    public function test_sin_coincidencias_locales_y_sin_clave_devuelve_vacio(): void
    {
        Http::fake();

        $respuesta = $this->getJson('/api/v1/geo/sugerencias?q=zzz ciudad inventada')
            ->assertStatus(200);

        $this->assertSame('none', $respuesta->json('data.fuente'));
        $this->assertSame([], $respuesta->json('data.suggestions'));
        Http::assertNothingSent();
    }

    public function test_sin_coincidencias_locales_consulta_geoapify(): void
    {
        config(['geo.geoapify_key' => 'test-key']);
        Http::fake([
            'api.geoapify.com/*' => Http::response([
                'type' => 'FeatureCollection',
                'features' => [
                    [
                        'properties' => [
                            'formatted' => 'Carrera 7 # 72-41, Bogotá D.C., Colombia',
                            'city' => 'Bogotá D.C.',
                            'state' => 'Bogotá D.C.',
                            'street' => 'Carrera 7',
                            'housenumber' => '72-41',
                            'postcode' => '110221',
                        ],
                    ],
                ],
            ]),
        ]);

        $respuesta = $this->getJson('/api/v1/geo/sugerencias?q=carrera 7 72')
            ->assertStatus(200);

        $this->assertSame('geoapify', $respuesta->json('data.fuente'));
        $sugerencia = $respuesta->json('data.suggestions.0');
        $this->assertSame('Carrera 7 72-41', $sugerencia['direccion']);
        $this->assertSame('Bogotá D.C.', $sugerencia['ciudad']);
        $this->assertSame('110221', $sugerencia['codigo_postal']);
        $this->assertSame('geoapify', $sugerencia['fuente']);

        Http::assertSent(function ($request) {
            return str_contains($request->url(), 'api.geoapify.com')
                && $request['apiKey'] === 'test-key'
                && $request['filter'] === 'countrycode:co';
        });
    }

    public function test_geoapify_caido_devuelve_lo_local_sin_error(): void
    {
        config(['geo.geoapify_key' => 'test-key']);
        Http::fake(['api.geoapify.com/*' => Http::response('boom', 500)]);

        $respuesta = $this->getJson('/api/v1/geo/sugerencias?q=bogota')
            ->assertStatus(200);

        $this->assertSame('local', $respuesta->json('data.fuente'));
        $this->assertNotEmpty($respuesta->json('data.suggestions'));
    }

    public function test_limita_a_30_por_minuto(): void
    {
        Http::fake();

        // El contador del throttle lo comparten todas las llamadas a esta
        // misma URI en el proceso, así que se dispara hasta ver el 429.
        $exitos = 0;
        $limitado = false;
        for ($i = 1; $i <= 35; $i++) {
            $respuesta = $this->getJson('/api/v1/geo/sugerencias?q=calle test '.$i);
            if ($respuesta->status() === 429) {
                $limitado = true;
                break;
            }
            $respuesta->assertStatus(200);
            $exitos++;
        }

        $this->assertTrue($limitado, 'La ruta debía responder 429 al superar el límite');
        $this->assertGreaterThan(0, $exitos);
    }
}
