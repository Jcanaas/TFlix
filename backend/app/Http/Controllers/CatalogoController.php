<?php

namespace App\Http\Controllers;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Validator;

class CatalogoController extends Controller
{
    public function tendencias(Request $peticion): JsonResponse
    {
        return $this->consultarCatalogo($peticion, false);
    }

    public function buscar(Request $peticion): JsonResponse
    {
        return $this->consultarCatalogo($peticion, true);
    }

    public function buscarPersonas(Request $peticion): JsonResponse
    {
        return $this->consultarCatalogo($peticion, true, personas: true);
    }

    private function consultarCatalogo(Request $peticion, bool $busqueda, bool $personas = false): JsonResponse
    {
        $reglas = ['pagina' => ['sometimes', 'required', 'integer', 'between:1,500']];
        if ($busqueda) {
            $reglas['consulta'] = ['required', 'string', 'max:255'];
        }

        $parametros = $peticion->query();
        $validacion = Validator::make($parametros, $reglas);
        if ($validacion->fails() || ($busqueda && (! is_string($parametros['consulta'] ?? null) || trim($parametros['consulta']) === ''))) {
            return response()->json(['error' => 'Los parámetros de consulta no son válidos.'], 422);
        }

        $clave = config('services.tmdb.key');
        if (! is_string($clave) || trim($clave) === '') {
            return response()->json(['error' => 'El catálogo no está configurado.'], 503);
        }

        $pagina = (int) ($parametros['pagina'] ?? 1);
        $argumentos = ['api_key' => $clave, 'language' => 'es-ES', 'page' => $pagina];
        if ($busqueda) {
            $argumentos['query'] = trim($parametros['consulta']);
        }

        $ruta = $personas ? 'search/person' : ($busqueda ? 'search/multi' : 'trending/all/day');
        try {
            $respuesta = Http::acceptJson()->connectTimeout(5)->timeout(10)->get(
                'https://api.themoviedb.org/3/'.$ruta,
                $argumentos,
            );
        } catch (ConnectionException $excepcion) {
            return response()->json(['error' => 'El catálogo no está disponible temporalmente.'], 502);
        }

        $estructura = json_decode($respuesta->body());
        $datos = $respuesta->json();
        if (! $respuesta->successful() || ! is_array($datos)
            || ! is_object($estructura) || ! is_array($estructura->results ?? null)
            || ! is_int($datos['page'] ?? null) || $datos['page'] !== $pagina
            || ! is_int($datos['total_pages'] ?? null) || $datos['total_pages'] < 0
            || ! is_int($datos['total_results'] ?? null) || $datos['total_results'] < 0
            || ! is_array($datos['results'] ?? null) || ! array_is_list($datos['results'])) {
            return response()->json(['error' => 'El catálogo no está disponible temporalmente.'], 502);
        }

        $resultados = [];
        foreach ($datos['results'] as $elemento) {
            if ($personas) {
                if (! is_array($elemento) || ! is_int($elemento['id'] ?? null) || $elemento['id'] < 1
                    || ! is_string($elemento['name'] ?? null) || trim($elemento['name']) === '') {
                    return response()->json(['error' => 'El catálogo no está disponible temporalmente.'], 502);
                }
                $resultados[] = [
                    'id' => $elemento['id'],
                    'tipo' => 'persona',
                    'nombre' => $elemento['name'],
                    'foto' => is_string($elemento['profile_path'] ?? null) ? $elemento['profile_path'] : null,
                    'oficio' => match ($elemento['known_for_department'] ?? null) {
                        'Acting' => 'Reparto',
                        'Directing' => 'Dirección',
                        'Writing' => 'Guion',
                        'Production' => 'Producción',
                        default => null,
                    },
                ];

                continue;
            }
            if (! is_array($elemento) || ! in_array($elemento['media_type'] ?? null, ['movie', 'tv', 'person'], true)) {
                return response()->json(['error' => 'El catálogo no está disponible temporalmente.'], 502);
            }
            if ($elemento['media_type'] === 'person') {
                continue;
            }

            $pelicula = $elemento['media_type'] === 'movie';
            $titulo = $pelicula ? 'title' : 'name';
            $fecha = $pelicula ? 'release_date' : 'first_air_date';
            if (! is_int($elemento['id'] ?? null) || $elemento['id'] < 1
                || ! is_string($elemento[$titulo] ?? null) || trim($elemento[$titulo]) === ''
                || (isset($elemento['poster_path']) && ! is_string($elemento['poster_path']))
                || (isset($elemento[$fecha]) && ! is_string($elemento[$fecha]))) {
                return response()->json(['error' => 'El catálogo no está disponible temporalmente.'], 502);
            }

            $resultados[] = [
                'id' => $elemento['id'],
                'tipo' => $pelicula ? 'pelicula' : 'serie',
                'titulo' => $elemento[$titulo],
                'poster' => $elemento['poster_path'] ?? null,
                'fecha_estreno' => $elemento[$fecha] ?? null,
            ];
        }

        return response()->json([
            'pagina' => $datos['page'],
            'total_paginas' => $datos['total_pages'],
            'total_resultados' => $datos['total_results'],
            'resultados' => $resultados,
        ]);
    }

    public function peliculas(Request $peticion): JsonResponse
    {
        $validacion = Validator::make($peticion->query(), [
            'pagina' => ['sometimes', 'required', 'integer', 'between:1,500'],
            'genero' => ['sometimes', 'required', 'integer', 'between:1,99999'],
            'anio' => ['sometimes', 'required', 'integer', 'between:1888,'.(now()->year + 5)],
            'nota' => ['sometimes', 'required', 'numeric', 'between:0,10'],
        ]);

        if ($validacion->fails()) {
            return response()->json(['error' => 'Comprueba la página, el género, el año o la nota mínima.'], 422);
        }

        $clave = config('services.tmdb.key');
        if (! is_string($clave) || trim($clave) === '') {
            return response()->json(['error' => 'El catálogo no está configurado.'], 503);
        }

        $consulta = $validacion->validated();
        $parametros = ['api_key' => $clave, 'language' => 'es-ES', 'page' => (int) ($consulta['pagina'] ?? 1)];
        $filtros = [];
        foreach (['genero' => 'with_genres', 'anio' => 'primary_release_year', 'nota' => 'vote_average.gte'] as $filtro => $destino) {
            if (isset($consulta[$filtro])) {
                $filtros[$destino] = $filtro === 'nota' ? (float) $consulta[$filtro] : (int) $consulta[$filtro];
            }
        }
        $ruta = $filtros ? 'discover/movie' : 'movie/popular';

        try {
            $respuesta = Http::acceptJson()->connectTimeout(5)->timeout(10)->get('https://api.themoviedb.org/3/'.$ruta, $parametros + $filtros);
        } catch (ConnectionException $excepcion) {
            return response()->json(['error' => 'El catálogo no está disponible temporalmente.'], 502);
        }

        $datos = $respuesta->json();
        if (! $respuesta->successful() || ! is_array($datos)
            || ! is_int($datos['page'] ?? null) || ! is_int($datos['total_pages'] ?? null)
            || ! is_int($datos['total_results'] ?? null) || ! is_array($datos['results'] ?? null)
            || ! array_is_list($datos['results'])) {
            return response()->json(['error' => 'El catálogo no está disponible temporalmente.'], 502);
        }

        $peliculas = [];
        foreach ($datos['results'] as $pelicula) {
            if (! is_array($pelicula) || ! is_int($pelicula['id'] ?? null) || ! is_string($pelicula['title'] ?? null)) {
                return response()->json(['error' => 'El catálogo no está disponible temporalmente.'], 502);
            }

            $peliculas[] = [
                'id' => $pelicula['id'],
                'titulo' => $pelicula['title'],
                'sinopsis' => is_string($pelicula['overview'] ?? null) ? $pelicula['overview'] : null,
                'fecha_estreno' => is_string($pelicula['release_date'] ?? null) ? $pelicula['release_date'] : null,
                'poster' => is_string($pelicula['poster_path'] ?? null) ? $pelicula['poster_path'] : null,
            ];
        }

        return response()->json([
            'pagina' => $datos['page'],
            'total_paginas' => $datos['total_pages'],
            'total_resultados' => $datos['total_results'],
            'peliculas' => $peliculas,
        ]);
    }
}
