<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Autocompletado de direcciones
    |--------------------------------------------------------------------------
    |
    | Fase 1 se resuelve con el dataset local (ciudades/departamentos de
    | Colombia). Si hay pocas coincidencias y hay clave de Geoapify, se
    | consulta el proxy del backend (la clave nunca se expone al frontend).
    |
    */

    'geoapify_key' => env('GEOAPIFY_API_KEY'),

    'geoapify_url' => 'https://api.geoapify.com/v1/geocode/autocomplete',

    'timeout' => (int) env('GEOAPIFY_TIMEOUT', 4),

    'cache_minutes' => (int) env('GEO_CACHE_MINUTES', 30),

    'local_limit' => 6,

    'geo_limit' => 6,

    'min_query' => 3,

    // Ciudades principales: nombre, departamento, código DANE (8) y postal.
    // El matching normaliza tildes, por eso se guardan con tilde.
    'ciudades' => [
        ['nombre' => 'Bogotá D.C.', 'departamento' => 'Bogotá D.C.', 'codigo' => '11001000', 'postal' => '110111'],
        ['nombre' => 'Medellín', 'departamento' => 'Antioquia', 'codigo' => '05001000', 'postal' => '050011'],
        ['nombre' => 'Envigado', 'departamento' => 'Antioquia', 'codigo' => '05250000', 'postal' => '052501'],
        ['nombre' => 'Itagüí', 'departamento' => 'Antioquia', 'codigo' => '05360000', 'postal' => '053601'],
        ['nombre' => 'Bello', 'departamento' => 'Antioquia', 'codigo' => '05081000', 'postal' => '050811'],
        ['nombre' => 'Apartadó', 'departamento' => 'Antioquia', 'codigo' => '05057000', 'postal' => null],
        ['nombre' => 'Cali', 'departamento' => 'Valle del Cauca', 'codigo' => '76001000', 'postal' => '760011'],
        ['nombre' => 'Palmira', 'departamento' => 'Valle del Cauca', 'codigo' => '76533000', 'postal' => '765331'],
        ['nombre' => 'Buenaventura', 'departamento' => 'Valle del Cauca', 'codigo' => '76109000', 'postal' => '761091'],
        ['nombre' => 'Barranquilla', 'departamento' => 'Atlántico', 'codigo' => '08001000', 'postal' => '080011'],
        ['nombre' => 'Cartagena', 'departamento' => 'Bolívar', 'codigo' => '13001000', 'postal' => '130011'],
        ['nombre' => 'Bucaramanga', 'departamento' => 'Santander', 'codigo' => '68001000', 'postal' => '680011'],
        ['nombre' => 'Floridablanca', 'departamento' => 'Santander', 'codigo' => '68276000', 'postal' => '682761'],
        ['nombre' => 'Cúcuta', 'departamento' => 'Norte de Santander', 'codigo' => '54001000', 'postal' => '540011'],
        ['nombre' => 'Ocaña', 'departamento' => 'Norte de Santander', 'codigo' => '54501000', 'postal' => '545011'],
        ['nombre' => 'Ibagué', 'departamento' => 'Tolima', 'codigo' => '73001000', 'postal' => '730011'],
        ['nombre' => 'Manizales', 'departamento' => 'Caldas', 'codigo' => '17001000', 'postal' => '170011'],
        ['nombre' => 'Pereira', 'departamento' => 'Risaralda', 'codigo' => '66001000', 'postal' => '660011'],
        ['nombre' => 'Dosquebradas', 'departamento' => 'Risaralda', 'codigo' => '66173000', 'postal' => '661731'],
        ['nombre' => 'Santa Marta', 'departamento' => 'Magdalena', 'codigo' => '47001000', 'postal' => '470011'],
        ['nombre' => 'Villavicencio', 'departamento' => 'Meta', 'codigo' => '50001000', 'postal' => '500011'],
        ['nombre' => 'Neiva', 'departamento' => 'Huila', 'codigo' => '41001000', 'postal' => '410011'],
        ['nombre' => 'Pasto', 'departamento' => 'Nariño', 'codigo' => '52001000', 'postal' => '520011'],
        ['nombre' => 'Tumaco', 'departamento' => 'Nariño', 'codigo' => '52161000', 'postal' => '521611'],
        ['nombre' => 'Montería', 'departamento' => 'Córdoba', 'codigo' => '23001000', 'postal' => '230011'],
        ['nombre' => 'Valledupar', 'departamento' => 'Cesar', 'codigo' => '20001000', 'postal' => '200011'],
        ['nombre' => 'Armenia', 'departamento' => 'Quindío', 'codigo' => '63001000', 'postal' => '630011'],
        ['nombre' => 'Popayán', 'departamento' => 'Cauca', 'codigo' => '19001000', 'postal' => '190011'],
        ['nombre' => 'Florencia', 'departamento' => 'Caquetá', 'codigo' => '18001000', 'postal' => '180011'],
        ['nombre' => 'Sincelejo', 'departamento' => 'Sucre', 'codigo' => '70001000', 'postal' => '700011'],
        ['nombre' => 'Riohacha', 'departamento' => 'La Guajira', 'codigo' => '44001000', 'postal' => '440011'],
        ['nombre' => 'Maicao', 'departamento' => 'La Guajira', 'codigo' => '44350000', 'postal' => '443501'],
        ['nombre' => 'Quibdó', 'departamento' => 'Chocó', 'codigo' => '27001000', 'postal' => '270011'],
        ['nombre' => 'Yopal', 'departamento' => 'Casanare', 'codigo' => '85001000', 'postal' => '850011'],
        ['nombre' => 'Mocoa', 'departamento' => 'Putumayo', 'codigo' => '86001000', 'postal' => '860011'],
        ['nombre' => 'Leticia', 'departamento' => 'Amazonas', 'codigo' => '91001000', 'postal' => '910011'],
        ['nombre' => 'San Andrés', 'departamento' => 'San Andrés y Providencia', 'codigo' => '88564000', 'postal' => '885641'],
        ['nombre' => 'Tunja', 'departamento' => 'Boyacá', 'codigo' => '15001000', 'postal' => '150011'],
        ['nombre' => 'Girardot', 'departamento' => 'Cundinamarca', 'codigo' => '25286000', 'postal' => '252861'],
        ['nombre' => 'Soacha', 'departamento' => 'Cundinamarca', 'codigo' => '25754000', 'postal' => '257541'],
        ['nombre' => 'Zipaquirá', 'departamento' => 'Cundinamarca', 'codigo' => '25790000', 'postal' => '257901'],
        ['nombre' => 'Facatativá', 'departamento' => 'Cundinamarca', 'codigo' => '25269000', 'postal' => '252691'],
        ['nombre' => 'Arauca', 'departamento' => 'Arauca', 'codigo' => '81001000', 'postal' => '810011'],
        ['nombre' => 'Inírida', 'departamento' => 'Guainía', 'codigo' => '94001000', 'postal' => '940011'],
        ['nombre' => 'San José del Guaviare', 'departamento' => 'Guaviare', 'codigo' => '95001000', 'postal' => '950011'],
        ['nombre' => 'Mitú', 'departamento' => 'Vaupés', 'codigo' => '97001000', 'postal' => '970011'],
        ['nombre' => 'Puerto Carreño', 'departamento' => 'Vichada', 'codigo' => '99001000', 'postal' => '990011'],
    ],

];
