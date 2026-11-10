<?php

namespace App\Http\Controllers;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Http;

class DetalleCatalogoController extends Controller
{
    public function detalle(string $tipo, string $id): JsonResponse
    {
        if (! in_array($tipo, ['pelicula', 'serie'], true) || ! $this->numeroValido($id, 1)) {
            return $this->error('Los parámetros de la ruta no son válidos.', 422);
        }

        $datos = $this->consultar(($tipo === 'pelicula' ? 'movie/' : 'tv/').$id);
        if ($datos instanceof JsonResponse) {
            return $datos;
        }

        $titulo = $tipo === 'pelicula' ? 'title' : 'name';
        $fecha = $tipo === 'pelicula' ? 'release_date' : 'first_air_date';
        if (! is_int($datos->id ?? null) || $datos->id !== (int) $id
            || ! is_string($datos->$titulo ?? null) || trim($datos->$titulo) === ''
            || ! $this->textoOpcional($datos, 'poster_path') || ! $this->textoOpcional($datos, 'overview')
            || ! $this->textoOpcional($datos, $fecha)) {
            return $this->errorDisponible();
        }

        $temporadas = [];
        if ($tipo === 'serie') {
            $temporadas = $this->normalizarLista($datos, 'seasons', 'season_number');
            if ($temporadas === null) {
                return $this->errorDisponible();
            }
        }

        return response()->json([
            'tipo' => $tipo, 'id' => $datos->id, 'titulo' => $datos->$titulo,
            'poster' => $datos->poster_path ?? null, 'sinopsis' => $datos->overview ?? null,
            'fecha_estreno' => $datos->$fecha ?? null, 'temporadas' => $temporadas,
        ]);
    }

    public function temporada(string $id, string $numero): JsonResponse
    {
        if (! $this->numeroValido($id, 1) || ! $this->numeroValido($numero, 0)) {
            return $this->error('Los parámetros de la ruta no son válidos.', 422);
        }

        $datos = $this->consultar('tv/'.$id.'/season/'.$numero);
        if ($datos instanceof JsonResponse) {
            return $datos;
        }

        $episodios = $this->normalizarLista($datos, 'episodes', 'episode_number');
        if (! is_int($datos->season_number ?? null) || $datos->season_number !== (int) $numero || $episodios === null) {
            return $this->errorDisponible();
        }

        return response()->json(['numero' => $datos->season_number, 'episodios' => $episodios]);
    }

    private function consultar(string $ruta): object
    {
        $clave = config('services.tmdb.key');
        if (! is_string($clave) || trim($clave) === '') {
            return $this->error('El catálogo no está configurado.', 503);
        }

        try {
            $respuesta = Http::acceptJson()->connectTimeout(5)->timeout(10)->get('https://api.themoviedb.org/3/'.$ruta, [
                'api_key' => $clave, 'language' => 'es-ES',
            ]);
        } catch (ConnectionException $excepcion) {
            return $this->errorDisponible();
        }

        if ($respuesta->status() === 404) {
            return $this->error('El título o la temporada no existe.', 404);
        }

        $datos = json_decode($respuesta->body());
        if (! $respuesta->successful() || ! is_object($datos)) {
            return $this->errorDisponible();
        }

        return $datos;
    }

    private function normalizarLista(object $datos, string $campo, string $numero): ?array
    {
        $lista = $datos->$campo ?? [];
        if (! is_array($lista)) {
            return null;
        }

        $resultado = [];
        foreach ($lista as $elemento) {
            if (! is_object($elemento) || ! is_int($elemento->$numero ?? null) || $elemento->$numero < 0
                || ! $this->textoOpcional($elemento, 'name')) {
                return null;
            }
            $resultado[] = ['numero' => $elemento->$numero, 'nombre' => $elemento->name ?? null];
        }

        return $resultado;
    }

    private function textoOpcional(object $datos, string $campo): bool
    {
        return ! isset($datos->$campo) || is_string($datos->$campo);
    }

    private function numeroValido(string $numero, int $minimo): bool
    {
        return preg_match('/\A(?:0|[1-9][0-9]*)\z/', $numero) === 1
            && filter_var($numero, FILTER_VALIDATE_INT, ['options' => ['min_range' => $minimo]]) !== false;
    }

    private function errorDisponible(): JsonResponse
    {
        return $this->error('El catálogo no está disponible temporalmente.', 502);
    }

    private function error(string $mensaje, int $estado): JsonResponse
    {
        return response()->json(['error' => $mensaje], $estado);
    }
}
