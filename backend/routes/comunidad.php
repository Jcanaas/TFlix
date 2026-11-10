<?php

use App\Http\Controllers\ComunidadController;
use Illuminate\Support\Facades\Route;

// Incluir desde web.php para heredar el middleware web (sesión y CSRF).
Route::prefix('comunidad')->group(function () {
    Route::get('csrf', [ComunidadController::class, 'csrf']);
    Route::post('registro', [ComunidadController::class, 'registro'])->middleware('throttle:5,1');
    Route::post('inicio', [ComunidadController::class, 'inicio'])->middleware('throttle:5,1');
    Route::get('usuario', [ComunidadController::class, 'usuario']);
    Route::get('peliculas/{pelicula}/resenas', [ComunidadController::class, 'resenas'])->where('pelicula', '[A-Za-z0-9_.-]{1,100}');

    Route::middleware('auth')->group(function () {
        Route::post('cierre', [ComunidadController::class, 'cierre']);
        Route::put('peliculas/{pelicula}/resena', [ComunidadController::class, 'guardarResena'])->where('pelicula', '[A-Za-z0-9_.-]{1,100}');
        Route::delete('peliculas/{pelicula}/resena', [ComunidadController::class, 'borrarResena'])->where('pelicula', '[A-Za-z0-9_.-]{1,100}');
        Route::get('favoritos', [ComunidadController::class, 'favoritos']);
        Route::put('favoritos/{pelicula}', [ComunidadController::class, 'guardarFavorito'])->where('pelicula', '[A-Za-z0-9_.-]{1,100}');
        Route::delete('favoritos/{pelicula}', [ComunidadController::class, 'borrarFavorito'])->where('pelicula', '[A-Za-z0-9_.-]{1,100}');
    });
});
