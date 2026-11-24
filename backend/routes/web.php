<?php

use App\Http\Controllers\ReproduccionesController;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

require __DIR__.'/comunidad.php';
require __DIR__.'/catalogo.php';

Route::post('/reproducciones', [ReproduccionesController::class, 'crear'])->middleware('throttle:10,1')->block(300, 30);
Route::get('/reproducciones/{id}/eventos', [ReproduccionesController::class, 'eventos'])->middleware('throttle:120,1');
Route::get('/reproducciones/{id}', [ReproduccionesController::class, 'estado'])->middleware('throttle:120,1');
Route::get('/reproducciones/{id}/video/{indice}/compatible', [ReproduccionesController::class, 'videoCompatible'])->middleware('throttle:60,1');
Route::get('/reproducciones/{id}/video/{indice}/inicio-real', [ReproduccionesController::class, 'inicioReal'])->middleware('throttle:60,1');
Route::get('/reproducciones/{id}/video/{indice}/miniaturas', [ReproduccionesController::class, 'miniaturas'])->middleware('throttle:120,1');
Route::get('/reproducciones/{id}/video/{indice}/subtitulos', [ReproduccionesController::class, 'subtitulos'])->middleware('throttle:30,1');
Route::get('/reproducciones/{id}/video/{indice}/subtitulo/{pista}', [ReproduccionesController::class, 'subtitulo'])->middleware('throttle:120,1');
Route::get('/reproducciones/{id}/video/{indice}/pistas', [ReproduccionesController::class, 'pistas'])->middleware('throttle:30,1');
Route::get('/reproducciones/{id}/video/{indice}/duracion', [ReproduccionesController::class, 'duracion'])->middleware('throttle:30,1');
Route::match(['GET', 'HEAD'], '/reproducciones/{id}/video/{indice}', [ReproduccionesController::class, 'video'])->middleware('throttle:120,1');
Route::delete('/reproducciones/{id}', [ReproduccionesController::class, 'eliminar'])->middleware('throttle:30,1')->block(300, 30);

$inicio = function (Request $peticion) {
    if ($peticion->expectsJson()) {
        return response()->json(['aplicacion' => 'TFlix'])->header('Vary', 'Accept');
    }

    return response()->view('inicio')->header('Vary', 'Accept');
};

Route::get('/', $inicio);
// Pantallas de detalle: las pinta la aplicación React según la URL.
Route::get('/{tipo}/{id}', $inicio)->where(['tipo' => 'pelicula|serie', 'id' => '[A-Za-z0-9_-]+']);
Route::get('/perfil/{id}', $inicio)->whereNumber('id');
Route::get('/persona/{id}', $inicio)->whereNumber('id');
Route::get('/anime/{tipo}/{id}', $inicio)->where(['tipo' => 'pelicula|serie', 'id' => '[A-Za-z0-9_-]+']);
