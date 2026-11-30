<?php

use App\Http\Controllers\BsoController;
use App\Http\Controllers\CatalogoAnimeController;
use App\Http\Controllers\CatalogoController;
use App\Http\Controllers\DetalleCatalogoController;
use App\Http\Controllers\FilasController;
use App\Http\Controllers\FuentesController;
use App\Http\Controllers\SubtitulosController;
use Illuminate\Support\Facades\Route;

Route::get('/catalogo/peliculas', [CatalogoController::class, 'peliculas'])->name('catalogo.peliculas');

Route::get('/catalogo/tendencias', [CatalogoController::class, 'tendencias'])->name('catalogo.tendencias');
Route::get('/catalogo/buscar', [CatalogoController::class, 'buscar'])->name('catalogo.buscar');
Route::get('/catalogo/buscar/personas', [CatalogoController::class, 'buscarPersonas'])->name('catalogo.buscar.personas');
Route::get('/catalogo/anime', [CatalogoAnimeController::class, 'buscar'])->name('catalogo.anime');
Route::get('/catalogo/anime-tendencia', [CatalogoAnimeController::class, 'tendencia'])->name('catalogo.anime.tendencia');
Route::get('/catalogo/filas/{clave}', FilasController::class)->name('catalogo.filas');
Route::get('/catalogo/estrenos-semana', [FilasController::class, 'estrenosSemana'])->middleware('throttle:30,1')->name('catalogo.estrenos.semana');
Route::get('/catalogo/anime/detalle/{id}/temporadas/{numero}', [CatalogoAnimeController::class, 'temporada']);
Route::get('/catalogo/anime/detalle/{id}', [CatalogoAnimeController::class, 'detalle']);
Route::get('/catalogo/bso', [BsoController::class, 'buscar'])->middleware('throttle:30,1')->name('catalogo.bso');
Route::get('/catalogo/bso/obra/{tipo}/{id}', [BsoController::class, 'obra'])->middleware('throttle:30,1')->whereIn('tipo', ['pelicula', 'serie'])->whereNumber('id')->name('catalogo.bso.obra');
Route::get('/catalogo/bso/pista', [BsoController::class, 'pista'])->middleware('throttle:30,1')->name('catalogo.bso.pista');
Route::get('/catalogo/bso/{id}', [BsoController::class, 'album'])->middleware('throttle:60,1')->whereNumber('id')->name('catalogo.bso.album');
Route::get('/catalogo/fuentes', FuentesController::class)->middleware('throttle:10,1')->block(300, 30);
Route::get('/catalogo/subtitulos', [SubtitulosController::class, 'buscar'])->middleware('throttle:20,1');
Route::get('/catalogo/subtitulos/{id}', [SubtitulosController::class, 'descargar'])->where('id', '(?:[1-9][0-9]{0,11}|s[0-9a-f]{16})')->middleware('throttle:10,1');
Route::get('/catalogo/coleccion/{id}', [DetalleCatalogoController::class, 'coleccion']);
Route::get('/catalogo/persona/{id}', [DetalleCatalogoController::class, 'persona']);
Route::get('/catalogo/detalle/serie/{id}/temporadas/{numero}', [DetalleCatalogoController::class, 'temporada']);
Route::get('/catalogo/detalle/{tipo}/{id}', [DetalleCatalogoController::class, 'detalle']);
