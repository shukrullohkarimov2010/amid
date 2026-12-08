<?php

/*
|--------------------------------------------------------------------------
| Cross-Origin Resource Sharing
|--------------------------------------------------------------------------
|
| Без этого файла Laravel разрешает запросы к /api/* с любого источника ('*').
| API защищён токеном Sanctum, поэтому чтение чужими страницами без токена
| невозможно, но открытый список источников — лишняя поверхность. Здесь
| разрешены только адреса из CORS_ALLOWED_ORIGINS (через запятую);
| по умолчанию — только APP_URL. Куки сессии для запросов с других источников
| не отдаются (supports_credentials = false).
*/

return [

    'paths' => ['api/*', 'sanctum/csrf-cookie'],

    'allowed_methods' => ['GET', 'POST', 'PUT', 'PATCH', 'DELETE', 'OPTIONS'],

    'allowed_origins' => array_values(array_filter(array_map(
        'trim',
        explode(',', (string) env('CORS_ALLOWED_ORIGINS', (string) env('APP_URL', ''))),
    ))),

    'allowed_origins_patterns' => [],

    'allowed_headers' => ['Content-Type', 'Authorization', 'Accept', 'X-Requested-With', 'X-CSRF-TOKEN', 'X-XSRF-TOKEN'],

    'exposed_headers' => [],

    'max_age' => 600,

    'supports_credentials' => false,

];
