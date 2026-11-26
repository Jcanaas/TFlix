<?php

use App\Http\Middleware\IniciarSesion;
use App\Http\Middleware\SesionStreaming;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Illuminate\Session\Middleware\StartSession;
use Sentry\Laravel\Integration;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->web(prepend: [SesionStreaming::class], replace: [StartSession::class => IniciarSesion::class]);
        // En producción nginx (en la misma máquina) termina el HTTPS: solo se hace caso a X-Forwarded-* si vienen de él.
        $middleware->trustProxies(at: ['127.0.0.1', '::1']);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        Integration::handles($exceptions);   // Sentry es opcional: sin DSN no envía nada (ver config/sentry.php)
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );
    })->create();
