<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;

class SesionStreaming
{
    public function handle(Request $peticion, Closure $siguiente)
    {
        if ($peticion->is('catalogo/fuentes', 'reproducciones', 'reproducciones/*')) {
            $sesion = config('session.driver');
            $almacen = config('session.block_store') ?? config('cache.default');
            $cache = config("cache.stores.$almacen.driver");
            $valido = in_array($sesion, ['file', 'database'], true)
                && in_array($cache, ['file', 'database', 'redis', 'memcached', 'dynamodb'], true);
            // Los almacenes en memoria solo sirven para pruebas en el mismo proceso.
            $valido = $valido || (app()->environment('testing') && $sesion === 'array' && $cache === 'array');
            if (! $valido) {
                return response()->json(['error' => 'Las fuentes y la reproducción no están disponibles ahora mismo por un problema de configuración del servidor. Avisa a quien administra TFlix.'], 503)->header('Cache-Control', 'no-store');
            }
        }

        return $siguiente($peticion);
    }
}
