<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Proveedores de envío
    |--------------------------------------------------------------------------
    |
    | La Fase 8 implementa adaptadores multi-carrier. El carrier activo por
    | defecto se define con SHIPPING_CARRIER en el .env. Los stubs devuelven
    | datos simulados para desarrollo; integra credenciales reales cuando
    | estén disponibles.
    |
    */

    'default' => env('SHIPPING_CARRIER', 'servientrega'),

    'providers' => [
        'servientrega' => [
            'username' => env('SERVIENTREGA_USERNAME'),
            'password' => env('SERVIENTREGA_PASSWORD'),
            'base_url' => env('SERVIENTREGA_BASE_URL', 'https://mobile.servientrega.com/ApiIngresoCLientes'),
            'soap_url' => env('SERVIENTREGA_SOAP_URL', 'http://web.servientrega.com:8081/GeneracionGuias.asmx'),
            'origen_pais' => env('SERVIENTREGA_ORIGEN_PAIS', 1),
            'origen_ciudad' => env('SERVIENTREGA_ORIGEN_CIUDAD'),
            'id_producto' => env('SERVIENTREGA_ID_PRODUCTO', 1),
        ],
        'coordinadora' => [
            'api_key' => env('COORDINADORA_API_KEY'),
            'clave' => env('COORDINADORA_CLAVE'),
            'usuario' => env('COORDINADORA_USUARIO'),
            'nit' => env('COORDINADORA_NIT'),
            'div' => env('COORDINADORA_DIV', '00'),
            'cuenta' => env('COORDINADORA_CUENTA'),
            'producto' => env('COORDINADORA_PRODUCTO', 1),
            'nivel_servicio' => env('COORDINADORA_NIVEL_SERVICIO', 1),
            'cotizador_url' => env('COORDINADORA_COTIZADOR_URL', 'https://sandbox.coordinadora.com/ags/1.4/server.php'),
            'guias_url' => env('COORDINADORA_GUIAS_URL', 'https://sandboxbe.coordinadora.com/agw/ws/guias/1.4/server.php'),
            'guias_namespace' => env('COORDINADORA_GUIAS_NS', 'https://sandboxbe.coordinadora.com/agw/ws/guias/1.4/server.php'),
            'origen_ciudad' => env('COORDINADORA_ORIGEN_CIUDAD'),
            'origen_direccion' => env('COORDINADORA_ORIGEN_DIRECCION'),
            'origen_telefono' => env('COORDINADORA_ORIGEN_TELEFONO'),
            'origen_nombre' => env('COORDINADORA_ORIGEN_NOMBRE'),
        ],
        'dhl' => [
            'api_key' => env('DHL_API_KEY'),
            'api_secret' => env('DHL_API_SECRET'),
            'account' => env('DHL_ACCOUNT'),
            'base_url' => env('DHL_BASE_URL', 'https://express.api.dhl.com/mydhlapi'),
            'product_code' => env('DHL_PRODUCT_CODE', 'N'),
            'origen_pais' => env('DHL_ORIGEN_PAIS', 'CO'),
            'origen_ciudad' => env('DHL_ORIGEN_CIUDAD'),
            'origen_codigo_postal' => env('DHL_ORIGEN_CODIGO_POSTAL'),
            'origen_direccion' => env('DHL_ORIGEN_DIRECCION'),
            'origen_telefono' => env('DHL_ORIGEN_TELEFONO'),
            'origen_nombre' => env('DHL_ORIGEN_NOMBRE'),
        ],
        'fedex' => [
            'api_key' => env('FEDEX_API_KEY'),
            'api_secret' => env('FEDEX_API_SECRET'),
            'account' => env('FEDEX_ACCOUNT'),
            'base_url' => env('FEDEX_BASE_URL', 'https://apis.fedex.com'),
            'service_type' => env('FEDEX_SERVICE_TYPE', 'FEDEX_EXPRESS_SAVER'),
            'origen_pais' => env('FEDEX_ORIGEN_PAIS', 'CO'),
            'origen_ciudad' => env('FEDEX_ORIGEN_CIUDAD'),
            'origen_codigo_postal' => env('FEDEX_ORIGEN_CODIGO_POSTAL'),
            'origen_direccion' => env('FEDEX_ORIGEN_DIRECCION'),
            'origen_telefono' => env('FEDEX_ORIGEN_TELEFONO'),
            'origen_nombre' => env('FEDEX_ORIGEN_NOMBRE'),
        ],
        'interrapidisimo' => [
            'usuario' => env('INTERRAPIDISIMO_USUARIO'),
            'clave' => env('INTERRAPIDISIMO_CLAVE'),
            'api_key' => env('INTERRAPIDISIMO_API_KEY'),
            'cliente_id' => env('INTERRAPIDISIMO_CLIENTE_ID'),
            'base_url' => env('INTERRAPIDISIMO_BASE_URL', 'https://www3.interrapidisimo.com'),
            'servicio_id' => env('INTERRAPIDISIMO_SERVICIO_ID', 1),
            'tipo_entrega' => env('INTERRAPIDISIMO_TIPO_ENTREGA', 1),
            'tipo_envio' => env('INTERRAPIDISIMO_TIPO_ENVIO', 1),
            'origen_ciudad' => env('INTERRAPIDISIMO_ORIGEN_CIUDAD'),
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Paquete por defecto
    |--------------------------------------------------------------------------
    |
    | Dimensiones (cm) usadas por las APIs de transportistas cuando la
    | cotización no incluye largo/ancho/alto.
    |
    */

    'default_package' => [
        'largo' => (int) env('SHIPPING_DEFAULT_LARGO', 20),
        'ancho' => (int) env('SHIPPING_DEFAULT_ANCHO', 15),
        'alto' => (int) env('SHIPPING_DEFAULT_ALTO', 10),
    ],

    /*
    |--------------------------------------------------------------------------
    | Códigos DANE de ciudades principales (8 dígitos)
    |--------------------------------------------------------------------------
    |
    | Se usan para resolver el nombre de la ciudad destino cuando la API del
    | transportista exige código DANE (Coordinadora, Inter Rapidísimo). Si la
    | dirección trae el código numérico se usa directamente.
    |
    */

    'dane_cities' => [
        'bogota' => '11001000',
        'medellin' => '05001000',
        'cali' => '76001000',
        'barranquilla' => '08001000',
        'bucaramanga' => '68001000',
        'cartagena' => '13001000',
        'cucuta' => '54001000',
        'pereira' => '66001000',
        'manizales' => '17001000',
        'santa_marta' => '47001000',
    ],

    'class_map' => [
        'servientrega' => \App\Services\Shipping\ServientregaProvider::class,
        'coordinadora' => \App\Services\Shipping\CoordinadoraProvider::class,
        'dhl' => \App\Services\Shipping\DHLProvider::class,
        'fedex' => \App\Services\Shipping\FedExProvider::class,
        'interrapidisimo' => \App\Services\Shipping\InterrapidisimoProvider::class,
    ],

    'base_cost' => env('SHIPPING_BASE_COST', 10000),

    'cost_per_kg' => env('SHIPPING_COST_PER_KG', 3000),

    /*
    |--------------------------------------------------------------------------
    | Tarifas
    |--------------------------------------------------------------------------
    |
    | El peso cobrable es el mayor entre el peso real y el volumétrico
    | (largo × ancho × alto en cm / divisor). Cada zona aplica un
    | multiplicador de costo y una estimación de días propia.
    |
    */

    'volumetric_divisor' => env('SHIPPING_VOLUMETRIC_DIVISOR', 5000),

    'zones' => [
        'local' => [
            'multiplier' => (float) env('SHIPPING_ZONE_LOCAL_MULT', 1.0),
            'estimated_days' => (int) env('SHIPPING_ZONE_LOCAL_DAYS', 2),
        ],
        'nacional' => [
            'multiplier' => (float) env('SHIPPING_ZONE_NACIONAL_MULT', 1.3),
            'estimated_days' => (int) env('SHIPPING_ZONE_NACIONAL_DAYS', 4),
        ],
        'internacional' => [
            'multiplier' => (float) env('SHIPPING_ZONE_INTL_MULT', 2.5),
            'estimated_days' => (int) env('SHIPPING_ZONE_INTL_DAYS', 7),
        ],
    ],

    'local_countries' => ['colombia', 'co'],

    'local_cities' => [
        'bogota', 'bogotá', 'medellin', 'medellín', 'cali', 'barranquilla',
        'bucaramanga', 'cartagena', 'cucuta', 'pereira', 'manizales', 'santa marta',
    ],

    'rate_multipliers' => [
        'servientrega' => (float) env('SERVIENTREGA_RATE_MULT', 1.0),
        'coordinadora' => (float) env('COORDINADORA_RATE_MULT', 0.95),
        'dhl' => (float) env('DHL_RATE_MULT', 1.8),
        'fedex' => (float) env('FEDEX_RATE_MULT', 1.9),
        'interrapidisimo' => (float) env('INTERRAPIDISIMO_RATE_MULT', 1.05),
    ],

    /*
    |--------------------------------------------------------------------------
    | Páginas públicas de rastreo (link externo en /seguimiento)
    |--------------------------------------------------------------------------
    |
    | Plantillas configurables; `:numero` se reemplaza por la guía. Si la API
    | del transportista devuelve su propia `tracking_url`, se usa esa.
    |
    */

    'tracking_urls' => [
        'servientrega' => 'https://www.servientrega.com/Tracking/ResultadoTracking?numGuia=:numero',
        'coordinadora' => 'https://www.coordinadora.com/portal/our-runs/rastreo-de-envios/?numero_guia=:numero',
        'dhl' => 'https://www.dhl.com/co-es/home/tracking.html?tracking-id=:numero',
        'fedex' => 'https://www.fedex.com/fedextrack/?trknbr=:numero',
        'interrapidisimo' => 'https://www.interrapidisimo.com/seguimiento-de-guia/?codigo=:numero',
    ],
];