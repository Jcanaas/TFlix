<?php

namespace App\Http\Controllers;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Validator;

class CatalogoAnimeController extends Controller
{
    public function buscar(Request $peticion): JsonResponse
    {
        $parametros = $peticion->query();
        $validacion = Validator::make($parametros, ['consulta' => ['required', 'string', 'max:255']]);
        if ($validacion->fails() || array_diff(array_keys($parametros), ['consulta'])
            || ! is_string($parametros['consulta'] ?? null) || trim($parametros['consulta']) === '') {
            return $this->error('Los parámetros de búsqueda de anime no son válidos.', 422);
        }

        try {
            $respuesta = Http::accept('application/vnd.api+json')->withoutRedirecting()->connectTimeout(5)->timeout(10)
                ->get('https://kitsu.io/api/edge/anime', [
                    'filter[text]' => trim($parametros['consulta']), 'page[limit]' => 20,
                ]);
        } catch (ConnectionException) {
            return $this->error('El catálogo de anime no está disponible temporalmente.', 502);
        }

        $metas = $respuesta->json('data');
        if (! $respuesta->successful() || ! is_array($metas) || ! array_is_list($metas) || count($metas) > 20) {
            return $this->error('El catálogo de anime no está disponible temporalmente.', 502);
        }

        $resultados = $this->normalizar($metas);

        return response()->json([
            'pagina' => 1, 'total_paginas' => 1, 'total_resultados' => count($resultados),
            'resultados' => $resultados,
        ])->header('Cache-Control', 'no-store');
    }

    public function tendencia(): JsonResponse
    {
        try {
            $respuesta = Http::accept('application/vnd.api+json')->withoutRedirecting()->connectTimeout(5)->timeout(10)
                ->get('https://kitsu.io/api/edge/trending/anime', ['limit' => 20]);
        } catch (ConnectionException) {
            return $this->error('El catálogo de anime no está disponible temporalmente.', 502);
        }

        $metas = $respuesta->json('data');
        if (! $respuesta->successful() || ! is_array($metas) || ! array_is_list($metas) || count($metas) > 20) {
            return $this->error('El catálogo de anime no está disponible temporalmente.', 502);
        }

        $resultados = $this->normalizar($metas);

        return response()->json([
            'pagina' => 1, 'total_paginas' => 1, 'total_resultados' => count($resultados),
            'resultados' => $resultados,
        ])->header('Cache-Control', 'no-store');
    }

    /** @return list<array<string, mixed>> */
    private function normalizar(array $metas): array
    {
        $resultados = [];
        foreach ($metas as $meta) {
            $atributos = $meta['attributes'] ?? null;
            $nombre = is_array($atributos) ? ($atributos['canonicalTitle'] ?? $atributos['titles']['en'] ?? null) : null;
            if (! is_array($meta) || ($meta['type'] ?? null) !== 'anime'
                || ! is_string($meta['id'] ?? null) || ! preg_match('/\A[1-9][0-9]{0,11}\z/', $meta['id'])
                || ! is_string($nombre) || trim($nombre) === '') {
                continue;
            }
            $resultados[] = [
                'id' => $meta['id'], 'tipo' => 'serie', 'catalogo' => 'anime',
                'titulo' => trim($nombre), 'poster' => $this->posterSeguro($atributos['posterImage']['medium'] ?? null),
                'fecha_estreno' => is_string($atributos['startDate'] ?? null) ? $atributos['startDate'] : null,
            ];
        }

        return $resultados;
    }

    public function detalle(string $id): JsonResponse
    {
        if (! $this->idKitsuValido($id)) {
            return $this->error('El identificador de anime no es válido.', 422);
        }

        $meta = $this->consultar($id);
        if ($meta instanceof JsonResponse) {
            return $meta;
        }
        $atributos = $meta['attributes'] ?? null;
        $nombre = is_array($atributos) ? ($atributos['canonicalTitle'] ?? $atributos['titles']['en'] ?? null) : null;
        $episodios = is_array($atributos) ? ($atributos['episodeCount'] ?? null) : null;
        if (($meta['type'] ?? null) !== 'anime' || ($meta['id'] ?? null) !== $id
            || ! is_array($atributos) || ! is_string($nombre) || trim($nombre) === ''
            || ($episodios !== null && (! is_int($episodios) || $episodios < 0 || $episodios > 9999))) {
            return $this->error('El detalle de anime no está disponible temporalmente.', 502);
        }

        return response()->json([
            'tipo' => 'serie', 'catalogo' => 'anime', 'id' => $id,
            'titulo' => trim($nombre), 'poster' => $this->posterSeguro($atributos['posterImage']['medium'] ?? null),
            'sinopsis' => is_string($atributos['synopsis'] ?? null) ? $atributos['synopsis'] : null,
            'fecha_estreno' => is_string($atributos['startDate'] ?? null) ? $atributos['startDate'] : null,
            'temporadas' => is_int($episodios) && $episodios > 0 ? [['numero' => 1, 'nombre' => 'Temporada 1']] : [],
        ])->header('Cache-Control', 'no-store');
    }

    public function temporada(string $id, string $numero): JsonResponse
    {
        if (! $this->idKitsuValido($id) || $numero !== '1') {
            return $this->error('Los parámetros de la temporada no son válidos.', 422);
        }

        $meta = $this->consultar($id);
        if ($meta instanceof JsonResponse) {
            return $meta;
        }
        $episodios = $meta['attributes']['episodeCount'] ?? null;
        if (! is_int($episodios) || $episodios < 0 || $episodios > 9999) {
            return $this->error('Los episodios de anime no están disponibles temporalmente.', 502);
        }
        $salida = $episodios > 0
            ? array_map(fn ($episodio) => ['numero' => $episodio, 'nombre' => null], range(1, $episodios))
            : [];

        return response()->json(['numero' => (int) $numero, 'episodios' => $salida])
            ->header('Cache-Control', 'no-store');
    }

    private function consultar(string $id): array|JsonResponse
    {
        try {
            $respuesta = Http::accept('application/vnd.api+json')->withoutRedirecting()->connectTimeout(5)->timeout(10)
                ->get("https://kitsu.io/api/edge/anime/$id");
        } catch (ConnectionException) {
            return $this->error('El catálogo de anime no está disponible temporalmente.', 502);
        }

        $meta = $respuesta->json('data');
        if (! $respuesta->successful() || ! is_array($meta)) {
            return $this->error('El catálogo de anime no está disponible temporalmente.', 502);
        }

        return $meta;
    }

    private function posterSeguro(mixed $poster): ?string
    {
        if (! is_string($poster) || strlen($poster) > 2048) {
            return null;
        }
        $partes = parse_url($poster);
        if (! is_array($partes) || ($partes['scheme'] ?? null) !== 'https'
            || ! in_array($partes['host'] ?? null, ['media.kitsu.io', 'media.kitsu.app'], true)
            || isset($partes['user']) || isset($partes['pass']) || isset($partes['port']) || isset($partes['fragment'])) {
            return null;
        }

        return $poster;
    }

    private function idKitsuValido(string $id): bool
    {
        return preg_match('/\A[1-9][0-9]{0,11}\z/', $id) === 1;
    }

    private function error(string $mensaje, int $codigo): JsonResponse
    {
        return response()->json(['error' => $mensaje], $codigo)->header('Cache-Control', 'no-store');
    }
}
