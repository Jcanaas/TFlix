<?php

namespace App\Http\Controllers;

use Carbon\Carbon;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

class FilasController extends Controller
{
    /** Filas fijas del inicio: clave => [ruta TMDB, parámetros, tipo de contenido]. */
    private const FILAS = [
        'series-populares' => ['tv/popular', [], 'serie'],
        'accion' => ['discover/movie', ['with_genres' => 28], 'pelicula'],
        'comedia' => ['discover/movie', ['with_genres' => 35], 'pelicula'],
        'terror' => ['discover/movie', ['with_genres' => 27], 'pelicula'],
        'ciencia-ficcion' => ['discover/movie', ['with_genres' => 878], 'pelicula'],
        'animacion' => ['discover/movie', ['with_genres' => 16], 'pelicula'],
        'drama' => ['discover/movie', ['with_genres' => 18], 'pelicula'],
    ];

    private const MAXIMO_SERIES = 20;

    private const DIAS = ['domingo', 'lunes', 'martes', 'miércoles', 'jueves', 'viernes', 'sábado'];

    private const MESES = ['', 'ene', 'feb', 'mar', 'abr', 'may', 'jun', 'jul', 'ago', 'sep', 'oct', 'nov', 'dic'];

    public function __invoke(string $clave): JsonResponse
    {
        if (! isset(self::FILAS[$clave])) {
            return response()->json(['error' => 'La fila no existe.'], 404);
        }

        $apiKey = config('services.tmdb.key');
        if (! is_string($apiKey) || trim($apiKey) === '') {
            return response()->json(['error' => 'El catálogo no está configurado.'], 503);
        }

        [$ruta, $parametros, $tipo] = self::FILAS[$clave];
        try {
            $respuesta = Http::acceptJson()->connectTimeout(5)->timeout(10)->get('https://api.themoviedb.org/3/'.$ruta, [
                'api_key' => $apiKey, 'language' => 'es-ES', 'page' => 1, 'sort_by' => 'popularity.desc',
            ] + $parametros);
        } catch (ConnectionException $excepcion) {
            return $this->noDisponible();
        }

        $datos = $respuesta->json();
        if (! $respuesta->successful() || ! is_array($datos) || ! is_array($datos['results'] ?? null)
            || ! array_is_list($datos['results'])) {
            return $this->noDisponible();
        }

        $resultados = $this->normalizarTitulos($datos['results'], $tipo);
        if ($resultados === null) {
            return $this->noDisponible();
        }

        return response()->json([
            'pagina' => 1, 'total_paginas' => 1, 'total_resultados' => count($resultados), 'resultados' => $resultados,
        ]);
    }

    /**
     * Estrenos de cine en España y próximos episodios de las series que la persona sigue,
     * limitados a la semana actual (lunes a domingo, hora de Madrid).
     */
    public function estrenosSemana(Request $peticion): JsonResponse
    {
        $clave = config('services.tmdb.key');
        if (! is_string($clave) || trim($clave) === '') {
            return response()->json(['error' => 'El catálogo no está configurado.'], 503);
        }

        $desde = Carbon::today('Europe/Madrid');
        $hasta = $desde->copy()->endOfWeek(Carbon::SUNDAY);
        $resultados = [];

        foreach ($this->estrenosCine($clave) as $pelicula) {
            if ($this->dentroDeLaSemana($pelicula['fecha_estreno'], $desde, $hasta)) {
                $resultados[] = $this->conFechaLegible($pelicula, $desde);
            }
        }

        foreach ($this->seriesSolicitadas($peticion->query('series')) as $id) {
            $episodio = $this->proximoEpisodioSerie($id, $clave);
            if ($episodio === null || ! $this->dentroDeLaSemana($episodio['fecha_estreno'], $desde, $hasta)) {
                continue;
            }
            $resultados[] = $this->conFechaLegible($episodio, $desde);
        }

        usort($resultados, fn (array $uno, array $dos): int => [$uno['fecha_estreno'], $uno['titulo']] <=> [$dos['fecha_estreno'], $dos['titulo']]);
        $resultados = array_slice($resultados, 0, 20);

        return response()->json([
            'pagina' => 1, 'total_paginas' => 1, 'total_resultados' => count($resultados),
            'desde' => $desde->toDateString(), 'hasta' => $hasta->toDateString(), 'resultados' => $resultados,
        ])->header('Cache-Control', 'private, no-store');
    }

    /** La página pública de TMDB se comparte; la semana se calcula en cada petición para no quedarse obsoleta. */
    private function estrenosCine(string $clave): array
    {
        $cache = 'tmdb:es-ES:ES:movie:upcoming:1';
        $guardados = Cache::get($cache);
        if (is_array($guardados)) {
            return $guardados;
        }
        try {
            $respuesta = Http::acceptJson()->connectTimeout(2)->timeout(4)->get('https://api.themoviedb.org/3/movie/upcoming', [
                'api_key' => $clave, 'language' => 'es-ES', 'region' => 'ES', 'page' => 1,
            ]);
        } catch (ConnectionException) {
            return [];
        }
        if (! $respuesta->successful()) {
            return [];
        }
        $datos = $respuesta->json();
        if (! is_array($datos) || ! is_array($datos['results'] ?? null) || ! array_is_list($datos['results'])) {
            return [];
        }

        $titulos = [];
        foreach ($datos['results'] as $elemento) {
            if (! is_array($elemento) || ! is_int($elemento['id'] ?? null) || $elemento['id'] < 1
                || ! is_string($elemento['title'] ?? null) || trim($elemento['title']) === ''
                || ! $this->fechaValida($elemento['release_date'] ?? null)
                || ($elemento['adult'] ?? false) === true || ($elemento['video'] ?? false) === true) {
                continue;
            }
            $titulos[] = [
                'id' => $elemento['id'], 'tipo' => 'pelicula', 'catalogo' => 'tmdb',
                'titulo' => $elemento['title'],
                'poster' => isset($elemento['poster_path']) && is_string($elemento['poster_path']) ? $elemento['poster_path'] : null,
                'fecha_estreno' => $elemento['release_date'], 'etiqueta' => 'Estreno',
            ];
        }
        Cache::put($cache, $titulos, now()->addHours(6));

        return $titulos;
    }

    /** El navegador envía solo identificadores de TMDB de «Seguir viendo» y «Mi lista»; no se guarda nada por cuenta. */
    private function seriesSolicitadas(mixed $crudo): array
    {
        if (! is_string($crudo) || trim($crudo) === '') {
            return [];
        }
        $ids = [];
        foreach (explode(',', $crudo) as $parte) {
            $parte = trim($parte);
            if (! preg_match('/^[1-9][0-9]{0,11}$/D', $parte)) {
                continue;
            }
            $id = (int) $parte;
            if (! in_array($id, $ids, true)) {
                $ids[] = $id;
            }
            if (count($ids) >= self::MAXIMO_SERIES) {
                break;
            }
        }

        return $ids;
    }

    private function proximoEpisodioSerie(int $id, string $clave): ?array
    {
        $cache = "tmdb:es-ES:tv:$id:proximo-episodio";
        $guardado = Cache::get($cache);
        if (is_array($guardado)) {
            return $guardado === [] ? null : $guardado;
        }
        try {
            $respuesta = Http::acceptJson()->connectTimeout(2)->timeout(4)->get("https://api.themoviedb.org/3/tv/$id", [
                'api_key' => $clave, 'language' => 'es-ES',
            ]);
        } catch (ConnectionException) {
            return null;
        }
        if (! $respuesta->successful()) {
            return null;
        }
        $datos = $respuesta->json();
        if (! is_array($datos) || ($datos['id'] ?? null) !== $id
            || ! is_string($datos['name'] ?? null) || trim($datos['name']) === '') {
            return null;
        }

        $siguiente = $datos['next_episode_to_air'] ?? null;
        $temporada = is_array($siguiente) ? ($siguiente['season_number'] ?? null) : null;
        $numero = is_array($siguiente) ? ($siguiente['episode_number'] ?? null) : null;
        $fecha = is_array($siguiente) ? ($siguiente['air_date'] ?? null) : null;
        if (! is_int($temporada) || $temporada < 0 || ! is_int($numero) || $numero < 1 || ! $this->fechaValida($fecha)) {
            Cache::put($cache, [], now()->addHours(6));

            return null;
        }
        $nombre = is_string($siguiente['name'] ?? null) && trim($siguiente['name']) !== '' ? trim($siguiente['name']) : null;
        $episodio = [
            'id' => $id, 'tipo' => 'serie', 'catalogo' => 'tmdb', 'titulo' => $datos['name'],
            'poster' => isset($datos['poster_path']) && is_string($datos['poster_path']) ? $datos['poster_path'] : null,
            'fecha_estreno' => $fecha, 'etiqueta' => "T$temporada E$numero",
            'episodio_nombre' => $nombre,
        ];
        Cache::put($cache, $episodio, now()->addHours(6));

        return $episodio;
    }

    private function fechaValida(mixed $fecha): bool
    {
        if (! is_string($fecha) || preg_match('/^[0-9]{4}-[0-9]{2}-[0-9]{2}$/D', $fecha) !== 1) {
            return false;
        }
        $dia = Carbon::createFromFormat('!Y-m-d', $fecha, 'Europe/Madrid');

        return $dia instanceof Carbon && $dia->format('Y-m-d') === $fecha;
    }

    private function dentroDeLaSemana(string $fecha, Carbon $desde, Carbon $hasta): bool
    {
        $dia = Carbon::createFromFormat('!Y-m-d', $fecha, 'Europe/Madrid');

        return $dia instanceof Carbon && ! $dia->lt($desde->copy()->startOfDay()) && ! $dia->gt($hasta);
    }

    private function conFechaLegible(array $item, Carbon $desde): array
    {
        $cuando = $this->textoFecha($item['fecha_estreno'], $desde);
        $item['cuando'] = $cuando;
        $item['etiqueta'] = $item['etiqueta'].' · '.$cuando;

        return $item;
    }

    private function textoFecha(string $fecha, Carbon $desde): string
    {
        $dia = Carbon::createFromFormat('!Y-m-d', $fecha, 'Europe/Madrid');
        $hoy = $desde->copy()->startOfDay();
        if ($dia->toDateString() === $hoy->toDateString()) {
            return 'Hoy';
        }
        if ($dia->toDateString() === $hoy->addDay()->toDateString()) {
            return 'Mañana';
        }

        return mb_convert_case(self::DIAS[(int) $dia->format('w')], MB_CASE_TITLE, 'UTF-8').' '.$dia->day.' '.self::MESES[(int) $dia->format('n')];
    }

    private function normalizarTitulos(array $elementos, string $tipo): ?array
    {
        $titulo = $tipo === 'pelicula' ? 'title' : 'name';
        $fecha = $tipo === 'pelicula' ? 'release_date' : 'first_air_date';
        $resultados = [];
        foreach ($elementos as $elemento) {
            if (! is_array($elemento) || ! is_int($elemento['id'] ?? null) || $elemento['id'] < 1
                || ! is_string($elemento[$titulo] ?? null) || trim($elemento[$titulo]) === ''
                || (isset($elemento['poster_path']) && ! is_string($elemento['poster_path']))
                || (isset($elemento[$fecha]) && ! is_string($elemento[$fecha]))) {
                return null;
            }
            $resultados[] = [
                'id' => $elemento['id'], 'tipo' => $tipo, 'titulo' => $elemento[$titulo],
                'poster' => $elemento['poster_path'] ?? null, 'fecha_estreno' => $elemento[$fecha] ?? null,
            ];
        }

        return $resultados;
    }

    public function porqueViste(Request $peticion): JsonResponse
    {
        $usuario = $peticion->user()->id;
        $origenes = DB::table('vistos as v')->join('resenas as r', function ($union) {
            $union->on('r.pelicula_id', '=', 'v.clave')->on('r.user_id', '=', 'v.user_id');
        })->where('v.user_id', $usuario)->where('v.marca', '')->where('v.clave', 'like', 'tmdb-pelicula-%')
            ->where('r.puntuacion', '>=', 4)->orderByDesc('v.created_at')->orderByDesc('v.id')
            ->select('v.clave', 'r.pelicula_titulo')->cursor()
            ->filter(fn ($origen) => preg_match('/^tmdb-pelicula-[1-9][0-9]{0,11}$/D', $origen->clave))->take(3)->all();

        $filas = [];
        $candidatas = [];
        foreach ($origenes as $origen) {
            $id = (int) substr($origen->clave, strlen('tmdb-pelicula-'));
            $titulos = $this->recomendaciones($id);
            if (! $titulos) {
                continue;
            }
            $filas[] = ['origen' => $id, 'titulo' => $origen->pelicula_titulo, 'resultados' => $titulos];
            foreach ($titulos as $titulo) {
                $candidatas[] = 'tmdb-pelicula-'.$titulo['id'];
            }
        }

        // Consultar solo las candidatas de esta página, no descargar todo el historial de la cuenta.
        $vistos = $candidatas ? DB::table('vistos')->where('user_id', $usuario)->where('marca', '')
            ->whereIn('clave', array_unique($candidatas))->pluck('clave')->all() : [];

        return response()->json(['filas' => $this->sinVistosNiDuplicados($filas, $vistos)])
            ->header('Cache-Control', 'private, no-store');
    }

    /** Solo se comparte la página pública de TMDB. Un fallo de una película no bloquea las demás ni se cachea. */
    private function recomendaciones(int $id): ?array
    {
        $cache = "tmdb:es-ES:movie:$id:recommendations:1";
        $guardadas = Cache::get($cache);
        if ($guardadas !== null) {
            return $guardadas;
        }
        $clave = config('services.tmdb.key');
        if (! is_string($clave) || trim($clave) === '') {
            return null;
        }
        try {
            $respuesta = Http::acceptJson()->connectTimeout(2)->timeout(4)->get("https://api.themoviedb.org/3/movie/$id/recommendations", [
                'api_key' => $clave, 'language' => 'es-ES', 'page' => 1,
            ]);
        } catch (ConnectionException) {
            return null;
        }
        if (! $respuesta->successful() || ! is_array($respuesta->object()->results ?? null)) {
            return null;
        }
        $titulos = $this->normalizarTitulos(array_slice($respuesta->json('results'), 0, 20), 'pelicula');
        if ($titulos !== null) {
            Cache::put($cache, $titulos, now()->addHours(6));
        }

        return $titulos;
    }

    /** La primera fila que propone una película la conserva; ni duplicados ni carruseles vacíos. */
    private function sinVistosNiDuplicados(array $filas, array $vistos): array
    {
        $excluir = array_fill_keys($vistos, true);
        $elegidas = [];
        foreach ($filas as $fila) {
            $resultados = [];
            foreach ($fila['resultados'] as $titulo) {
                $clave = 'tmdb-pelicula-'.$titulo['id'];
                if (! isset($excluir[$clave])) {
                    $resultados[] = $titulo;
                    $excluir[$clave] = true;
                }
            }
            if ($resultados) {
                $fila['resultados'] = $resultados;
                $elegidas[] = $fila;
            }
        }

        return $elegidas;
    }

    private function noDisponible(): JsonResponse
    {
        return response()->json(['error' => 'El catálogo no está disponible temporalmente.'], 502);
    }
}
