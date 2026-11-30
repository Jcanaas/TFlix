<?php

namespace App\Http\Controllers;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

/** Bandas sonoras de películas: álbumes y pistas con vista previa de 30 s (API pública de búsqueda de iTunes, sin clave). */
class BsoController extends Controller
{
    private const ITUNES = 'https://itunes.apple.com';

    private const HORAS_CACHE = 6;

    /** Busca álbumes de bandas sonoras por el título de la película. */
    public function buscar(Request $peticion): JsonResponse
    {
        $consulta = trim((string) $peticion->query('q', ''));
        if (mb_strlen($consulta) < 2 || mb_strlen($consulta) > 100) {
            return response()->json(['error' => 'Escribe entre 2 y 100 caracteres.'], 422);
        }

        $resultados = $this->consultar('bso-buscar-'.sha1(mb_strtolower($consulta)), '/search', [
            'term' => $consulta.' soundtrack', 'entity' => 'album', 'media' => 'music', 'limit' => 25, 'country' => 'ES',
        ]);
        if ($resultados === null) {
            return response()->json(['error' => 'El servicio de música no está disponible ahora mismo. Prueba de nuevo en un rato.'], 502);
        }

        $candidatos = collect($resultados)
            ->filter(fn ($a): bool => is_object($a) && is_int($a->collectionId ?? null) && is_string($a->collectionName ?? null) && $this->esBandaSonora($a))
            ->values();
        // Si algún álbum nombra todas las palabras del título, solo esos; si no (título en español, por ejemplo), los que devuelve la búsqueda.
        $exactos = $candidatos->filter(fn (object $a): bool => $this->nombraTodasLasPalabras($a->collectionName, $consulta));
        $albumes = ($exactos->isNotEmpty() ? $exactos : $candidatos)
            ->map(fn (object $a): array => $this->resumenAlbum($a))->values()->take(12)->all();

        return response()->json(['albumes' => $albumes]);
    }

    /** Pistas de un álbum, cada una con su vista previa y su duración completa. */
    public function album(int|string $id): JsonResponse
    {
        if (! is_numeric($id) || (int) $id < 1) {
            return response()->json(['error' => 'Álbum no válido.'], 422);
        }
        $resultados = $this->consultar('bso-album-'.(int) $id, '/lookup', ['id' => (int) $id, 'entity' => 'song', 'country' => 'ES']);
        if ($resultados === null) {
            return response()->json(['error' => 'El servicio de música no está disponible ahora mismo. Prueba de nuevo en un rato.'], 502);
        }

        $coleccion = collect($resultados)->first(fn ($r): bool => is_object($r) && ($r->wrapperType ?? null) === 'collection');
        if ($coleccion === null) {
            return response()->json(['error' => 'No se ha encontrado ese álbum.'], 404);
        }
        $pistas = collect($resultados)
            ->filter(fn ($r): bool => is_object($r) && ($r->wrapperType ?? null) === 'track' && is_string($r->trackName ?? null))
            ->map(fn (object $p): array => [
                'numero' => is_int($p->trackNumber ?? null) ? $p->trackNumber : 0,
                'nombre' => $p->trackName,
                'artista' => is_string($p->artistName ?? null) ? $p->artistName : '',
                'duracion_ms' => is_int($p->trackTimeMillis ?? null) ? $p->trackTimeMillis : null,
                'vista_previa' => $this->urlApple($p->previewUrl ?? null),
            ])
            ->sortBy('numero')->values()->all();

        return response()->json(['album' => $this->resumenAlbum($coleccion), 'pistas' => $pistas]);
    }

    /**
     * Audio oficial de YouTube de UNA pista: se busca por título, artista y álbum y solo se acepta un vídeo incrustable cuyo título
     * nombre la pista y cuya duración coincida con la de la pista del álbum (así no salen versiones, ediciones ni remixes).
     * La clave de la API nunca sale del servidor; el resultado se guarda para ahorrar cuota.
     */
    public function pista(Request $peticion): JsonResponse
    {
        $nombre = trim((string) $peticion->query('nombre', ''));
        $artista = trim((string) $peticion->query('artista', ''));
        $album = trim((string) $peticion->query('album', ''));
        $duracion = $peticion->query('duracion_ms');
        if ($nombre === '' || mb_strlen($nombre) > 150 || mb_strlen($artista) > 100 || mb_strlen($album) > 150
            || ($duracion !== null && (! is_numeric($duracion) || (int) $duracion < 1000 || (int) $duracion > 7_200_000))) {
            return response()->json(['error' => 'Datos de la pista no válidos.'], 422);
        }
        $clave = config('services.youtube.key');
        if (! is_string($clave) || $clave === '') {
            return response()->json(['error' => 'La reproducción completa no está configurada en este servidor.'], 503);
        }

        $cache = 'bso-pista-'.sha1(mb_strtolower("$nombre|$artista|$album|".(int) $duracion));
        $guardado = Cache::get($cache);
        if (is_array($guardado)) {
            return $guardado === [] ? response()->json(['error' => 'No hay audio oficial completo de esta pista.'], 404) : response()->json($guardado);
        }

        try {
            $busqueda = Http::withHeaders(['x-goog-api-key' => $clave])->withoutRedirecting()->connectTimeout(5)->timeout(10)
                ->get('https://www.googleapis.com/youtube/v3/search', [
                    'part' => 'snippet', 'type' => 'video', 'q' => trim("$nombre $artista $album"), 'maxResults' => 8, 'videoEmbeddable' => 'true', 'videoSyndicated' => 'true',
                ]);
            $ids = $busqueda->successful() ? collect($busqueda->object()->items ?? [])->map(fn ($i) => $i->id->videoId ?? null)
                ->filter(fn ($id): bool => is_string($id) && preg_match('/\A[A-Za-z0-9_-]{6,64}\z/', $id) === 1)->values()->all() : null;
            if ($ids === null) {
                return response()->json(['error' => 'YouTube no está disponible ahora mismo. Prueba de nuevo en un rato.'], 502);
            }
            $detalles = $ids === [] ? null : Http::withHeaders(['x-goog-api-key' => $clave])->withoutRedirecting()->connectTimeout(5)->timeout(10)
                ->get('https://www.googleapis.com/youtube/v3/videos', ['part' => 'snippet,contentDetails,status', 'id' => implode(',', $ids)]);
        } catch (ConnectionException) {
            return response()->json(['error' => 'YouTube no está disponible ahora mismo. Prueba de nuevo en un rato.'], 502);
        }
        if ($detalles !== null && ! $detalles->successful()) {
            return response()->json(['error' => 'YouTube no está disponible ahora mismo. Prueba de nuevo en un rato.'], 502);
        }

        $elegido = $this->mejorAudio($detalles?->object()->items ?? [], $nombre, $artista, $duracion === null ? null : (int) $duracion);
        Cache::put($cache, $elegido ?? [], now()->addDays($elegido === null ? 1 : 30));

        return $elegido === null ? response()->json(['error' => 'No hay audio oficial completo de esta pista.'], 404) : response()->json($elegido);
    }

    /**
     * @param  array<int, mixed>  $videos
     * @return array{id: string, titulo: string, canal: string, oficial: bool}|null
     */
    private function mejorAudio(array $videos, string $nombre, string $artista, ?int $duracionMs): ?array
    {
        $pista = $this->normalizar(preg_replace('/\s*[(\[].*?[)\]]/u', '', $nombre) ?? $nombre);
        $artista = $this->normalizar($artista);
        $candidatos = [];
        foreach ($videos as $v) {
            if (! is_object($v) || ! is_string($v->id ?? null) || ($v->status->embeddable ?? false) !== true) {
                continue;
            }
            $titulo = (string) ($v->snippet->title ?? '');
            $canal = (string) ($v->snippet->channelTitle ?? '');
            $normalizado = $this->normalizar($titulo);
            if ($pista === '' || ! str_contains($normalizado, $pista) || $this->esVersion($normalizado, $this->normalizar($nombre))) {
                continue;
            }
            $segundos = $this->segundos((string) ($v->contentDetails->duration ?? ''));
            $diferencia = $duracionMs === null || $segundos === null ? null : abs($segundos - $duracionMs / 1000);
            $oficial = (bool) preg_match('/- topic\z/i', $canal);
            // Con duración conocida debe coincidir (±3 s); sin ella solo se acepta el canal automático «- Topic» del propio artista.
            if (($duracionMs !== null && ($diferencia === null || $diferencia > 3)) || ($duracionMs === null && ! $oficial)) {
                continue;
            }
            $candidatos[] = [
                'id' => $v->id, 'titulo' => $titulo, 'canal' => $canal, 'oficial' => $oficial,
                'puntos' => ($oficial ? 100 : 0) + ($artista !== '' && str_contains($this->normalizar($canal), $artista) ? 50 : 0) - (int) round(($diferencia ?? 0) * 10),
            ];
        }
        usort($candidatos, fn (array $a, array $b): int => $b['puntos'] <=> $a['puntos']);

        return $candidatos === [] ? null : array_diff_key($candidatos[0], ['puntos' => 1]);
    }

    private function esVersion(string $titulo, string $nombreNormalizado): bool
    {
        foreach (['remix', 'cover', 'live', 'edit', 'sped up', 'slowed', 'reverb', '8d', 'nightcore', 'karaoke', 'tutorial', 'piano', 'guitar', 'reaction', 'trailer', 'scene', 'mashup', 'bass boosted', 'acoustic', 'orchestral version', 'epic version'] as $palabra) {
            if (preg_match('/\b'.preg_quote($palabra, '/').'\b/u', $titulo) === 1 && preg_match('/\b'.preg_quote($palabra, '/').'\b/u', $nombreNormalizado) !== 1) {
                return true;
            }
        }

        return false;
    }

    private function normalizar(string $texto): string
    {
        $texto = mb_strtolower(Str::ascii($texto));

        return trim(preg_replace('/[^a-z0-9]+/', ' ', $texto) ?? '');
    }

    private function segundos(string $iso): ?int
    {
        if (preg_match('/\APT(?:(\d+)H)?(?:(\d+)M)?(?:(\d+)S)?\z/', $iso, $m) !== 1) {
            return null;
        }

        return (int) ($m[1] ?? 0) * 3600 + (int) ($m[2] ?? 0) * 60 + (int) ($m[3] ?? 0);
    }

    private function resumenAlbum(object $a): array
    {
        return [
            'id' => $a->collectionId,
            'nombre' => $a->collectionName,
            'artista' => is_string($a->artistName ?? null) ? $a->artistName : '',
            'anio' => is_string($a->releaseDate ?? null) ? substr($a->releaseDate, 0, 4) : null,
            'pistas' => is_int($a->trackCount ?? null) ? $a->trackCount : null,
            'portada' => $this->portada($a->artworkUrl100 ?? null),
            ...$this->enlacesApple($a->collectionViewUrl ?? null),
        ];
    }

    private function nombraTodasLasPalabras(string $nombre, string $consulta): bool
    {
        $palabras = array_filter(preg_split('/[^\p{L}\p{N}]+/u', mb_strtolower($consulta)) ?: [], fn (string $p): bool => mb_strlen($p) >= 3);
        $nombre = mb_strtolower($nombre);

        return $palabras !== [] && collect($palabras)->every(fn (string $p): bool => str_contains($nombre, $p));
    }

    private function esBandaSonora(object $a): bool
    {
        $texto = mb_strtolower(($a->collectionName ?? '').' '.($a->primaryGenreName ?? ''));

        return (bool) preg_match('/soundtrack|banda sonora|motion picture|\bscore\b|\bost\b|bandas sonoras/u', $texto);
    }

    /** Solo se aceptan imágenes y audios servidos por Apple (nunca una dirección arbitraria). */
    private function urlApple(mixed $url): ?string
    {
        if (! is_string($url) || preg_match('#\Ahttps://[a-z0-9.-]+\.(?:mzstatic|apple)\.com/#i', $url) !== 1) {
            return null;
        }

        return $url;
    }

    /**
     * Página del álbum en Apple Music y su versión incrustable: ahí las canciones suenan enteras si la persona tiene Apple Music.
     *
     * @return array{enlace: ?string, incrustado: ?string}
     */
    private function enlacesApple(mixed $url): array
    {
        if (! is_string($url) || preg_match('#\Ahttps://music\.apple\.com/[a-z]{2}/album/[A-Za-z0-9%._-]+/\d+#', $url, $coincidencia) !== 1) {
            return ['enlace' => null, 'incrustado' => null];
        }

        return ['enlace' => $coincidencia[0], 'incrustado' => str_replace('https://music.apple.com/', 'https://embed.music.apple.com/', $coincidencia[0])];
    }

    private function portada(mixed $url): ?string
    {
        $url = $this->urlApple($url);

        return $url === null ? null : preg_replace('#/\d+x\d+bb\.#', '/600x600bb.', $url);
    }

    /** @return array<int, mixed>|null null si el servicio falla. */
    private function consultar(string $clave, string $ruta, array $parametros): ?array
    {
        $guardado = Cache::get($clave);
        if (is_array($guardado)) {
            return json_decode(json_encode($guardado));
        }
        try {
            $respuesta = Http::withoutRedirecting()->connectTimeout(5)->timeout(10)->get(self::ITUNES.$ruta, $parametros);
        } catch (ConnectionException) {
            return null;
        }
        $datos = $respuesta->object();
        if (! $respuesta->successful() || ! is_object($datos) || ! is_array($datos->results ?? null)) {
            return null;
        }
        Cache::put($clave, json_decode(json_encode($datos->results), true), now()->addHours(self::HORAS_CACHE));

        return $datos->results;
    }
}
