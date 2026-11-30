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

        $datos = $this->consultar(($tipo === 'pelicula' ? 'movie/' : 'tv/').$id, ['append_to_response' => $tipo === 'pelicula' ? 'videos,credits,recommendations,images,release_dates' : 'videos,credits,recommendations,images,content_ratings', 'include_image_language' => 'es,en,null', 'include_video_language' => 'es,en']);
        if ($datos instanceof JsonResponse) {
            return $datos;
        }

        $titulo = $tipo === 'pelicula' ? 'title' : 'name';
        $fecha = $tipo === 'pelicula' ? 'release_date' : 'first_air_date';
        if (! is_int($datos->id ?? null) || $datos->id !== (int) $id
            || ! is_string($datos->$titulo ?? null) || trim($datos->$titulo) === ''
            || ! $this->textoOpcional($datos, 'poster_path') || ! $this->textoOpcional($datos, 'backdrop_path') || ! $this->textoOpcional($datos, 'overview')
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
            'poster' => $datos->poster_path ?? null, 'fondo' => $datos->backdrop_path ?? null,
            'trailer' => $this->trailer($datos), 'sinopsis' => $datos->overview ?? null,
            'fecha_estreno' => $datos->$fecha ?? null, 'temporadas' => $temporadas,
            'generos' => $this->generos($datos), 'duracion' => $this->duracion($datos, $tipo),
            'valoracion' => $this->valoracion($datos), 'direccion' => $this->direccion($datos, $tipo), 'reparto' => $this->reparto($datos),
            'eslogan' => is_string($datos->tagline ?? null) && trim($datos->tagline) !== '' ? trim($datos->tagline) : null,
            'clasificacion' => $this->clasificacion($datos, $tipo),
            'coleccion' => is_object($datos->belongs_to_collection ?? null) && is_int($datos->belongs_to_collection->id ?? null) && is_string($datos->belongs_to_collection->name ?? null)
                ? ['id' => $datos->belongs_to_collection->id, 'nombre' => $datos->belongs_to_collection->name] : null,
            'recomendadas' => $this->titulos($datos->recommendations->results ?? null, $tipo, 20),
            'extras' => $this->extras($datos), 'galeria' => $this->galeria($datos),
            'estado_serie' => $tipo === 'serie' ? $this->estadoSerie($datos) : null,
            'proximo_episodio' => $tipo === 'serie' ? $this->proximoEpisodio($datos) : null,
        ]);
    }

    /**
     * Saga a la que pertenece una película: nombre y sus películas por fecha de estreno.
     */
    public function coleccion(string $id): JsonResponse
    {
        if (! $this->numeroValido($id, 1)) {
            return $this->error('Los parámetros de la ruta no son válidos.', 422);
        }
        $datos = $this->consultar('collection/'.$id);
        if ($datos instanceof JsonResponse) {
            return $datos;
        }
        if (! is_int($datos->id ?? null) || $datos->id !== (int) $id || ! is_string($datos->name ?? null) || trim($datos->name) === '') {
            return $this->errorDisponible();
        }
        $partes = $this->titulos($datos->parts ?? null, 'pelicula', 40);
        usort($partes, fn (array $a, array $b): int => [$a['fecha_estreno'] === null, $a['fecha_estreno']] <=> [$b['fecha_estreno'] === null, $b['fecha_estreno']]);

        return response()->json(['id' => $datos->id, 'nombre' => trim($datos->name), 'peliculas' => $partes]);
    }

    /**
     * Títulos de TMDB en el formato del catálogo. «tipo» es el del título que se está viendo si el resultado no trae media_type.
     *
     * @return array<int, array<string, mixed>>
     */
    private function titulos(mixed $lista, string $tipo, int $maximo): array
    {
        if (! is_array($lista)) {
            return [];
        }
        $resultado = [];
        foreach ($lista as $elemento) {
            if (! is_object($elemento) || ! is_int($elemento->id ?? null)) {
                continue;
            }
            $medio = $elemento->media_type ?? ($tipo === 'pelicula' ? 'movie' : 'tv');
            $esPelicula = $medio === 'movie';
            $titulo = $esPelicula ? ($elemento->title ?? null) : ($elemento->name ?? null);
            if (! in_array($medio, ['movie', 'tv'], true) || ! is_string($titulo) || trim($titulo) === '') {
                continue;
            }
            $resultado[] = [
                'id' => $elemento->id, 'tipo' => $esPelicula ? 'pelicula' : 'serie', 'catalogo' => 'tmdb', 'titulo' => trim($titulo),
                'poster' => is_string($elemento->poster_path ?? null) ? $elemento->poster_path : null,
                'fecha_estreno' => $this->fechaOpcional($esPelicula ? ($elemento->release_date ?? null) : ($elemento->first_air_date ?? null)),
            ];
            if (count($resultado) === $maximo) {
                break;
            }
        }

        return $resultado;
    }

    /** Edad recomendada en España (o, si no hay, en EE. UU.): «12», «16», «TP», «PG-13»… */
    private function clasificacion(object $datos, string $tipo): ?string
    {
        $paises = $tipo === 'pelicula' ? ($datos->release_dates->results ?? null) : ($datos->content_ratings->results ?? null);
        if (! is_array($paises)) {
            return null;
        }
        foreach (['ES', 'US'] as $pais) {
            foreach ($paises as $entrada) {
                if (! is_object($entrada) || ($entrada->iso_3166_1 ?? null) !== $pais) {
                    continue;
                }
                $valores = $tipo === 'pelicula'
                    ? array_map(fn ($f) => is_object($f) ? ($f->certification ?? null) : null, is_array($entrada->release_dates ?? null) ? $entrada->release_dates : [])
                    : [$entrada->rating ?? null];
                foreach ($valores as $valor) {
                    if (is_string($valor) && preg_match('/\A[A-Za-z0-9+\- ]{1,10}\z/', trim($valor)) === 1 && trim($valor) !== '') {
                        return trim($valor);
                    }
                }
            }
        }

        return null;
    }

    /**
     * Vídeos de YouTube que no son el tráiler principal: teasers, escenas, entrevistas y making of.
     *
     * @return array<int, array{clave: string, nombre: string, tipo: string}>
     */
    private function extras(object $datos): array
    {
        $tipos = ['Teaser' => 'Teaser', 'Clip' => 'Escena', 'Featurette' => 'Reportaje', 'Behind the Scenes' => 'Detrás de las cámaras', 'Trailer' => 'Tráiler'];
        $principal = $this->trailer($datos);
        $resultado = [];
        foreach (is_array($datos->videos->results ?? null) ? $datos->videos->results : [] as $video) {
            if (! is_object($video) || ($video->site ?? null) !== 'YouTube' || ! is_string($video->key ?? null) || $video->key === $principal
                || preg_match('/\A[A-Za-z0-9_-]{6,20}\z/', $video->key) !== 1 || ! isset($tipos[$video->type ?? null]) || ! is_string($video->name ?? null)) {
                continue;
            }
            $resultado[] = ['clave' => $video->key, 'nombre' => mb_substr(trim($video->name), 0, 120), 'tipo' => $tipos[$video->type]];
            if (count($resultado) === 8) {
                break;
            }
        }

        return $resultado;
    }

    /** @return array<int, string> Rutas de fondos (backdrops) para una galería, hasta 8. */
    private function galeria(object $datos): array
    {
        $resultado = [];
        foreach (is_array($datos->images->backdrops ?? null) ? $datos->images->backdrops : [] as $imagen) {
            if (is_object($imagen) && is_string($imagen->file_path ?? null) && preg_match('/\A\/[A-Za-z0-9_-]+\.(?:jpg|jpeg|png|webp)\z/i', $imagen->file_path) === 1) {
                $resultado[] = $imagen->file_path;
            }
            if (count($resultado) === 8) {
                break;
            }
        }

        return $resultado;
    }

    private function estadoSerie(object $datos): ?string
    {
        return match ($datos->status ?? null) {
            'Returning Series', 'In Production', 'Planned', 'Pilot' => 'en emisión',
            'Ended' => 'finalizada',
            'Canceled' => 'cancelada',
            default => null,
        };
    }

    /** @return array{temporada: int, episodio: int, nombre: ?string, fecha: ?string}|null */
    private function proximoEpisodio(object $datos): ?array
    {
        $siguiente = $datos->next_episode_to_air ?? null;
        if (! is_object($siguiente) || ! is_int($siguiente->season_number ?? null) || ! is_int($siguiente->episode_number ?? null)) {
            return null;
        }

        return ['temporada' => $siguiente->season_number, 'episodio' => $siguiente->episode_number,
            'nombre' => is_string($siguiente->name ?? null) && trim($siguiente->name) !== '' ? trim($siguiente->name) : null, 'fecha' => $this->fechaOpcional($siguiente->air_date ?? null)];
    }

    /**
     * Ficha de una persona (reparto o dirección): datos básicos y su filmografía, separada en lo que ha actuado y lo que ha dirigido.
     */
    public function persona(string $id): JsonResponse
    {
        if (! $this->numeroValido($id, 1)) {
            return $this->error('Los parámetros de la ruta no son válidos.', 422);
        }

        $datos = $this->consultar('person/'.$id, ['append_to_response' => 'combined_credits']);
        if ($datos instanceof JsonResponse) {
            return $datos;
        }
        if (! is_int($datos->id ?? null) || $datos->id !== (int) $id || ! is_string($datos->name ?? null) || trim($datos->name) === ''
            || ! $this->textoOpcional($datos, 'profile_path') || ! $this->textoOpcional($datos, 'biography')) {
            return $this->errorDisponible();
        }

        $creditos = $datos->combined_credits ?? null;
        $actuacion = $this->filmografia($creditos->cast ?? null, 'character');
        $direccion = $this->filmografia(array_filter(is_array($creditos->crew ?? null) ? $creditos->crew : [], fn ($c) => is_object($c) && ($c->job ?? null) === 'Director'), null);
        $departamento = is_string($datos->known_for_department ?? null) ? $datos->known_for_department : null;

        return response()->json([
            'id' => $datos->id, 'nombre' => trim($datos->name), 'foto' => $datos->profile_path ?? null,
            'biografia' => isset($datos->biography) && trim($datos->biography) !== '' ? $datos->biography : null,
            'rol' => $departamento === 'Directing' ? 'direccion' : ($departamento === 'Acting' ? 'reparto' : ($direccion && ! $actuacion ? 'direccion' : 'reparto')),
            'nacimiento' => $this->fechaOpcional($datos->birthday ?? null), 'lugar_nacimiento' => is_string($datos->place_of_birth ?? null) ? $datos->place_of_birth : null,
            'actuacion' => $actuacion, 'direccion' => $direccion,
            'recomendaciones' => $this->recomendaciones($datos->id),
        ]);
    }

    /**
     * Lista editorial de «películas que recomienda» esta persona, si el equipo de TFlix ha reunido una (resources/recomendaciones-personas.json).
     * No la escribe ni la revisa la propia persona: la ficha lo dice. «fuente_url» es opcional y, si se rellena, se enseña como origen.
     *
     * @return array<string, mixed>|null
     */
    private function recomendaciones(int $personaId): ?array
    {
        $ruta = resource_path('recomendaciones-personas.json');
        $todas = is_file($ruta) ? json_decode((string) file_get_contents($ruta), true) : null;
        $lista = is_array($todas) ? ($todas[(string) $personaId] ?? null) : null;
        if (! is_array($lista) || ! is_array($lista['peliculas'] ?? null)) {
            return null;
        }
        $fuente = $lista['fuente_url'] ?? null;

        return [
            'aportada_por' => is_string($lista['aportada_por'] ?? null) ? $lista['aportada_por'] : 'el equipo de TFlix',
            'fuente_url' => is_string($fuente) && preg_match('#\Ahttps://#i', $fuente) === 1 ? $fuente : null,
            'peliculas' => array_values(array_map(fn (array $p): array => [
                'id' => $p['id'], 'tipo' => 'pelicula', 'catalogo' => 'tmdb', 'titulo' => $p['titulo'],
                'poster' => $p['poster'] ?? null, 'fecha_estreno' => $this->fechaOpcional($p['fecha_estreno'] ?? null), 'personaje' => null,
            ], array_filter($lista['peliculas'], fn ($p) => is_array($p) && is_int($p['id'] ?? null) && is_string($p['titulo'] ?? null)))),
        ];
    }

    /**
     * Títulos de una persona, sin repetir, con el más popular primero. «personaje» solo en el reparto.
     *
     * @return array<int, array<string, mixed>>
     */
    private function filmografia(mixed $lista, ?string $campoPersonaje): array
    {
        if (! is_array($lista)) {
            return [];
        }
        $vistos = [];
        $titulos = [];
        foreach ($lista as $credito) {
            $medio = is_object($credito) ? ($credito->media_type ?? null) : null;
            if (! in_array($medio, ['movie', 'tv'], true) || ! is_int($credito->id ?? null)) {
                continue;
            }
            $titulo = $medio === 'movie' ? ($credito->title ?? null) : ($credito->name ?? null);
            if (! is_string($titulo) || trim($titulo) === '' || isset($vistos[$medio.$credito->id])) {
                continue;
            }
            $vistos[$medio.$credito->id] = true;
            $fecha = $medio === 'movie' ? ($credito->release_date ?? null) : ($credito->first_air_date ?? null);
            $titulos[] = [
                'id' => $credito->id, 'tipo' => $medio === 'movie' ? 'pelicula' : 'serie', 'catalogo' => 'tmdb', 'titulo' => trim($titulo),
                'poster' => is_string($credito->poster_path ?? null) ? $credito->poster_path : null, 'fecha_estreno' => $this->fechaOpcional($fecha),
                'personaje' => $campoPersonaje && is_string($credito->$campoPersonaje ?? null) && trim($credito->$campoPersonaje) !== '' ? trim($credito->$campoPersonaje) : null,
                'popularidad' => is_numeric($credito->popularity ?? null) ? (float) $credito->popularity : 0.0,
            ];
        }
        usort($titulos, fn (array $a, array $b): int => $b['popularidad'] <=> $a['popularidad']);

        return array_map(fn (array $titulo): array => array_diff_key($titulo, ['popularidad' => 1]), array_slice($titulos, 0, 60));
    }

    private function fechaOpcional(mixed $fecha): ?string
    {
        return is_string($fecha) && preg_match('/\A\d{4}(-\d{2}(-\d{2})?)?\z/', $fecha) === 1 ? $fecha : null;
    }

    /** @return array<int, string> */
    private function generos(object $datos): array
    {
        $generos = is_array($datos->genres ?? null) ? $datos->genres : [];

        return array_values(array_filter(array_map(fn ($g) => is_object($g) && is_string($g->name ?? null) && trim($g->name) !== '' ? trim($g->name) : null, $generos)));
    }

    private function duracion(object $datos, string $tipo): ?int
    {
        $minutos = $tipo === 'pelicula' ? ($datos->runtime ?? null) : (is_array($datos->episode_run_time ?? null) ? ($datos->episode_run_time[0] ?? null) : null);

        return is_int($minutos) && $minutos > 0 ? $minutos : null;
    }

    private function valoracion(object $datos): ?float
    {
        $nota = $datos->vote_average ?? null;

        return is_numeric($nota) && $nota > 0 && ($datos->vote_count ?? 0) > 0 ? round((float) $nota, 1) : null;
    }

    /**
     * Dirección de una película, o creadores de una serie.
     *
     * @return array<int, array{id: int, nombre: string}>
     */
    private function direccion(object $datos, string $tipo): array
    {
        $personas = $tipo === 'pelicula'
            ? array_filter(is_array($datos->credits->crew ?? null) ? $datos->credits->crew : [], fn ($c) => is_object($c) && ($c->job ?? null) === 'Director')
            : (is_array($datos->created_by ?? null) ? $datos->created_by : []);
        $resultado = [];
        foreach ($personas as $persona) {
            if (is_object($persona) && is_int($persona->id ?? null) && is_string($persona->name ?? null) && trim($persona->name) !== '' && ! isset($resultado[$persona->id])) {
                $resultado[$persona->id] = ['id' => $persona->id, 'nombre' => trim($persona->name)];
            }
        }

        return array_values($resultado);
    }

    /**
     * Los 14 primeros del reparto (TMDB ya los ordena por importancia).
     *
     * @return array<int, array{id: int, nombre: string, personaje: ?string, foto: ?string}>
     */
    private function reparto(object $datos): array
    {
        $cast = is_array($datos->credits->cast ?? null) ? $datos->credits->cast : [];
        $resultado = [];
        foreach ($cast as $actor) {
            if (! is_object($actor) || ! is_int($actor->id ?? null) || ! is_string($actor->name ?? null) || trim($actor->name) === '') {
                continue;
            }
            $resultado[] = [
                'id' => $actor->id, 'nombre' => trim($actor->name),
                'personaje' => is_string($actor->character ?? null) && trim($actor->character) !== '' ? trim($actor->character) : null,
                'foto' => is_string($actor->profile_path ?? null) ? $actor->profile_path : null,
            ];
            if (count($resultado) === 14) {
                break;
            }
        }

        return $resultado;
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

    private function consultar(string $ruta, array $extra = []): object
    {
        $clave = config('services.tmdb.key');
        if (! is_string($clave) || trim($clave) === '') {
            return $this->error('El catálogo no está configurado.', 503);
        }

        try {
            $respuesta = Http::acceptJson()->connectTimeout(5)->timeout(10)->get('https://api.themoviedb.org/3/'.$ruta, [
                'api_key' => $clave, 'language' => 'es-ES',
            ] + $extra);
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

    /** Clave de YouTube del mejor tráiler (resolución alta antes que baja, español antes que otro idioma y oficial antes que no oficial); null si no hay uno válido. */
    private function trailer(object $datos): ?string
    {
        $videos = $datos->videos->results ?? null;
        if (! is_array($videos)) {
            return null;
        }
        $mejor = null;
        $puntos = -1;
        foreach ($videos as $video) {
            if (! is_object($video) || ($video->site ?? null) !== 'YouTube' || ($video->type ?? null) !== 'Trailer'
                || ! is_string($video->key ?? null) || preg_match('/\A[A-Za-z0-9_-]{6,20}\z/', $video->key) !== 1) {
                continue;
            }
            $resolucion = is_int($video->size ?? null) ? $video->size : 0;   // TMDB: 360, 480, 720 o 1080
            $valor = ($resolucion >= 1080 ? 4 : ($resolucion >= 720 ? 3 : 0)) + (($video->iso_639_1 ?? null) === 'es' ? 2 : 0) + (($video->official ?? false) === true ? 1 : 0);
            if ($valor > $puntos) {
                [$mejor, $puntos] = [$video->key, $valor];
            }
        }

        return $mejor;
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
