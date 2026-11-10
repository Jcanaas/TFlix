<?php

use App\Http\Controllers\CatalogoController;
use App\Http\Controllers\DetalleCatalogoController;
use App\Http\Controllers\FuentesController;
use Illuminate\Support\Facades\Route;

Route::get('/catalogo/peliculas', [CatalogoController::class, 'peliculas'])->name('catalogo.peliculas');

Route::get('/catalogo/tendencias', [CatalogoController::class, 'tendencias'])->name('catalogo.tendencias');
Route::get('/catalogo/buscar', [CatalogoController::class, 'buscar'])->name('catalogo.buscar');
Route::get('/catalogo/fuentes', FuentesController::class)->middleware('throttle:10,1')->block(300, 30);
Route::get('/catalogo/detalle/serie/{id}/temporadas/{numero}', [DetalleCatalogoController::class, 'temporada']);
Route::get('/catalogo/detalle/{tipo}/{id}', [DetalleCatalogoController::class, 'detalle']);
