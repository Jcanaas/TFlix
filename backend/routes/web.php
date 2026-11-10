<?php

use App\Http\Controllers\ReproduccionesController;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

require __DIR__.'/comunidad.php';
require __DIR__.'/catalogo.php';

Route::post('/reproducciones', [ReproduccionesController::class, 'crear'])->middleware('throttle:10,1')->block(300, 30);
Route::get('/reproducciones/{id}', [ReproduccionesController::class, 'estado'])->middleware('throttle:120,1');
Route::match(['GET', 'HEAD'], '/reproducciones/{id}/video/{indice}', [ReproduccionesController::class, 'video'])->middleware('throttle:120,1');
Route::delete('/reproducciones/{id}', [ReproduccionesController::class, 'eliminar'])->middleware('throttle:30,1')->block(300, 30);

Route::get('/', function (Request $peticion) {
    if ($peticion->expectsJson()) {
        return response()->json(['aplicacion' => 'TFlix'])->header('Vary', 'Accept');
    }

    return response()->view('inicio')->header('Vary', 'Accept');
});
