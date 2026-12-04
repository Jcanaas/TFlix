<?php

use App\Http\Controllers\AdministracionController;
use App\Http\Controllers\AlmacenamientoController;
use App\Http\Controllers\AsistenteController;
use App\Http\Controllers\BsoMinutosController;
use App\Http\Controllers\ColaboradoresListasController;
use App\Http\Controllers\ComunidadController;
use App\Http\Controllers\FilasController;
use App\Http\Controllers\InteraccionesResenasController;
use App\Http\Controllers\NotificacionesController;
use App\Http\Controllers\PerfilesController;
use App\Http\Controllers\SalasController;
use App\Http\Controllers\TitulosComunidadController;
use Illuminate\Support\Facades\Route;

// Incluir desde web.php para heredar el middleware web (sesión y CSRF).
Route::prefix('comunidad')->group(function () {
    Route::get('csrf', [ComunidadController::class, 'csrf']);
    Route::post('registro', [ComunidadController::class, 'registro'])->middleware('throttle:5,1');
    Route::post('inicio', [ComunidadController::class, 'inicio'])->middleware('throttle:5,1');
    Route::get('usuario', [ComunidadController::class, 'usuario']);
    Route::get('peliculas/{pelicula}/resenas', [ComunidadController::class, 'resenas'])->where('pelicula', '[A-Za-z0-9_.-]{1,100}');

    Route::get('resenas/{id}/comentarios', [InteraccionesResenasController::class, 'comentarios'])->middleware('throttle:120,1')->whereNumber('id');

    Route::get('bso/minutos', [BsoMinutosController::class, 'indice'])->middleware('throttle:60,1');
    Route::get('destacada', [AdministracionController::class, 'destacada'])->middleware('throttle:120,1');

    Route::get('usuarios', [PerfilesController::class, 'buscar'])->middleware('throttle:60,1');
    Route::get('usuarios/{id}', [PerfilesController::class, 'perfil'])->whereNumber('id');
    Route::get('imagenes/{archivo}', [PerfilesController::class, 'imagen'])->where('archivo', '[A-Za-z0-9]{40}\.(jpg|jpeg|png|webp|gif)');

    Route::post('titulos/{clave}/visita', [TitulosComunidadController::class, 'visita'])->middleware('throttle:60,1')->where('clave', '[A-Za-z0-9_-]{1,100}');
    Route::get('titulos/{clave}/resumen', [TitulosComunidadController::class, 'resumenTitulo'])->middleware('throttle:120,1')->where('clave', '[A-Za-z0-9_-]{1,100}');

    Route::middleware('auth')->group(function () {
        Route::post('asistente', [AsistenteController::class, 'chat'])->middleware('throttle:20,1');
        Route::post('bso/minutos', [BsoMinutosController::class, 'proponer'])->middleware('throttle:20,1');
        Route::put('bso/minutos/{id}/voto', [BsoMinutosController::class, 'votar'])->middleware('throttle:60,1')->whereNumber('id');
        Route::delete('bso/minutos/{id}/voto', [BsoMinutosController::class, 'quitarVoto'])->middleware('throttle:60,1')->whereNumber('id');
        Route::delete('bso/minutos/{id}', [BsoMinutosController::class, 'borrar'])->middleware('throttle:30,1')->whereNumber('id');
        Route::get('directorio', [PerfilesController::class, 'directorio'])->middleware('throttle:60,1');
        Route::get('porque-viste', [FilasController::class, 'porqueViste'])->middleware('throttle:30,1');
        Route::get('ajustes/almacenamiento', [AlmacenamientoController::class, 'mostrar'])->middleware('throttle:30,1');
        Route::post('ajustes/almacenamiento/limpiar', [AlmacenamientoController::class, 'limpiar'])->middleware('throttle:6,1');
        Route::post('resenas/{id}/comentarios', [InteraccionesResenasController::class, 'comentar'])->middleware('throttle:20,1')->whereNumber('id');
        Route::delete('comentarios/{id}', [InteraccionesResenasController::class, 'borrarComentario'])->middleware('throttle:30,1')->whereNumber('id');
        Route::put('resenas/{id}/me-gusta', [InteraccionesResenasController::class, 'darMeGusta'])->middleware('throttle:60,1')->whereNumber('id');
        Route::delete('resenas/{id}/me-gusta', [InteraccionesResenasController::class, 'quitarMeGusta'])->middleware('throttle:60,1')->whereNumber('id');
        Route::post('listas/{lista}/colaboradores', [ColaboradoresListasController::class, 'invitar'])->middleware('throttle:20,1')->whereNumber('lista');
        Route::delete('listas/{lista}/colaboradores/{usuario}', [ColaboradoresListasController::class, 'quitar'])->middleware('throttle:30,1')->whereNumber(['lista', 'usuario']);
        Route::get('invitaciones', [ColaboradoresListasController::class, 'invitaciones'])->middleware('throttle:60,1');
        Route::post('invitaciones/{lista}/aceptar', [ColaboradoresListasController::class, 'aceptar'])->middleware('throttle:30,1')->whereNumber('lista');
        Route::delete('invitaciones/{lista}', [ColaboradoresListasController::class, 'rechazar'])->middleware('throttle:30,1')->whereNumber('lista');
        // Contadores por operación y usuario: el polling no consume los límites de escritura.
        Route::post('salas', [SalasController::class, 'crear'])->middleware('throttle:10,1,salas-crear:');
        Route::post('salas/{codigo}/unirse', [SalasController::class, 'unirse'])->middleware('throttle:30,1,salas-unirse:');
        Route::get('salas/{codigo}', [SalasController::class, 'estado'])->middleware('throttle:120,1,salas-consultar:');
        Route::put('salas/{codigo}/estado', [SalasController::class, 'marcar'])->middleware('throttle:120,1,salas-sincronizar:');
        Route::post('salas/{codigo}/mensajes', [SalasController::class, 'mensaje'])->middleware('throttle:30,1,salas-chat:');
        Route::post('salas/{codigo}/invitar', [SalasController::class, 'invitar'])->middleware('throttle:20,1,salas-invitar:');
        Route::delete('salas/{codigo}/miembros/yo', [SalasController::class, 'salir'])->middleware('throttle:30,1,salas-salir:');
        Route::get('amigos', [NotificacionesController::class, 'amigos'])->middleware('throttle:60,1,amigos-consultar:');
        Route::post('recomendaciones', [NotificacionesController::class, 'recomendar'])->middleware('throttle:20,1,recomendaciones-crear:');
        Route::put('resenas/{id}/spoiler', [AdministracionController::class, 'marcarSpoiler'])->middleware('throttle:60,1')->whereNumber('id');
        Route::delete('resenas/{id}/spoiler', [AdministracionController::class, 'quitarSpoiler'])->middleware('throttle:60,1')->whereNumber('id');
        Route::delete('resenas/{id}', [AdministracionController::class, 'borrarResena'])->middleware('throttle:60,1')->whereNumber('id');
        Route::get('admin/usuarios', [AdministracionController::class, 'usuarios'])->middleware('throttle:60,1');
        Route::delete('admin/usuarios/{id}', [AdministracionController::class, 'borrarUsuario'])->middleware('throttle:30,1')->whereNumber('id');
        Route::put('admin/usuarios/{id}/admin', [AdministracionController::class, 'hacerAdmin'])->middleware('throttle:30,1')->whereNumber('id');
        Route::delete('admin/usuarios/{id}/admin', [AdministracionController::class, 'quitarAdmin'])->middleware('throttle:30,1')->whereNumber('id');
        Route::put('admin/destacada', [AdministracionController::class, 'fijarDestacada'])->middleware('throttle:30,1');
        Route::delete('admin/destacada', [AdministracionController::class, 'quitarDestacada'])->middleware('throttle:30,1');
        Route::get('notificaciones', [NotificacionesController::class, 'indice'])->middleware('throttle:60,1,notificaciones-consultar:');
        Route::get('notificaciones/nuevas', [NotificacionesController::class, 'nuevas'])->middleware('throttle:40,1,notificaciones-nuevas:');
        Route::post('notificaciones/leidas', [NotificacionesController::class, 'leerTodas'])->middleware('throttle:30,1,notificaciones-leer-todas:');
        Route::patch('notificaciones/{id}/leida', [NotificacionesController::class, 'leer'])->middleware('throttle:60,1,notificaciones-leer:')->whereNumber('id');
        Route::get('actividad', [TitulosComunidadController::class, 'actividad']);
        Route::get('vistos', [TitulosComunidadController::class, 'vistos']);
        Route::post('vistos/importar', [TitulosComunidadController::class, 'importarVistos']);
        Route::put('vistos/{clave}', [TitulosComunidadController::class, 'marcarVisto'])->where('clave', '[A-Za-z0-9_-]{1,100}');
        Route::delete('vistos/{clave}', [TitulosComunidadController::class, 'quitarVisto'])->where('clave', '[A-Za-z0-9_-]{1,100}');
        Route::post('perfil', [PerfilesController::class, 'actualizar'])->middleware('throttle:20,1');
        Route::put('usuarios/{id}/seguir', [PerfilesController::class, 'seguir'])->whereNumber('id');
        Route::delete('usuarios/{id}/seguir', [PerfilesController::class, 'dejarDeSeguir'])->whereNumber('id');
        Route::get('listas', [PerfilesController::class, 'listas']);
        Route::post('listas', [PerfilesController::class, 'crearLista']);
        Route::post('listas/principal/importar', [PerfilesController::class, 'importarPrincipal']);
        Route::patch('listas/{lista}', [PerfilesController::class, 'actualizarLista'])->whereNumber('lista');
        Route::delete('listas/{lista}', [PerfilesController::class, 'borrarLista'])->whereNumber('lista');
        Route::put('listas/{lista}/elementos', [PerfilesController::class, 'anadirElemento'])->whereNumber('lista');
        Route::delete('listas/{lista}/elementos/{clave}', [PerfilesController::class, 'quitarElemento'])->whereNumber('lista')->where('clave', '[A-Za-z0-9_-]{1,100}');
        Route::post('cierre', [ComunidadController::class, 'cierre']);
        Route::put('peliculas/{pelicula}/resena', [ComunidadController::class, 'guardarResena'])->where('pelicula', '[A-Za-z0-9_.-]{1,100}');
        Route::delete('peliculas/{pelicula}/resena', [ComunidadController::class, 'borrarResena'])->where('pelicula', '[A-Za-z0-9_.-]{1,100}');
        Route::get('favoritos', [ComunidadController::class, 'favoritos']);
        Route::put('favoritos/{pelicula}', [ComunidadController::class, 'guardarFavorito'])->where('pelicula', '[A-Za-z0-9_.-]{1,100}');
        Route::delete('favoritos/{pelicula}', [ComunidadController::class, 'borrarFavorito'])->where('pelicula', '[A-Za-z0-9_.-]{1,100}');
    });
});
