<?php

use App\Servicios\FiltroSentry;

/*
| Sentry es opcional: sin SENTRY_LARAVEL_DSN en .env no se envía nada. Lo demás (valores por defecto) viene del paquete
| sentry/sentry-laravel; aquí solo se fijan las opciones de privacidad de TFlix.
*/
return [
    'dsn' => env('SENTRY_LARAVEL_DSN', env('SENTRY_DSN')),
    'environment' => env('SENTRY_ENVIRONMENT', env('APP_ENV')),

    // Privacidad: nada de datos personales ni de trazas con URLs.
    'send_default_pii' => false,
    'traces_sample_rate' => null,
    'profiles_sample_rate' => null,
    'enable_logs' => false,
    'before_send' => [FiltroSentry::class, 'evento'],
    'before_send_transaction' => [FiltroSentry::class, 'descartar'],
    'before_breadcrumb' => [FiltroSentry::class, 'migaDePan'],

    'breadcrumbs' => [
        'logs' => false,
        'cache' => false,
        'sql_queries' => false,
        'sql_bindings' => false,
        'queue_info' => false,
        'command_info' => false,
        'http_client_requests' => false,
        'notifications' => false,
    ],
];
