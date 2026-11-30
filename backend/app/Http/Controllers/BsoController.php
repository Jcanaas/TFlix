<?php

namespace App\Http\Controllers;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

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
     * Vídeo de YouTube (largo e incrustable) con la banda sonora, para oír las canciones enteras sin cuenta.
     * La clave de la API nunca sale del servidor y la respuesta se guarda un día para ahorrar cuota.
     */
    public function youtube(Request $peticion): JsonResponse
    {
        $consulta = trim((string) $peticion->query('q', ''));
        if (mb_strlen($consulta) < 2 || mb_strlen($consulta) > 150) {
            return response()->json(['error' => 'Escribe entre 2 y 150 caracteres.'], 422);
        }
        $clave = config('services.youtube.key');
        if (! is_string($clave) || $clave === '') {
            return response()->json(['error' => 'La reproducción completa no está configurada en este servidor.'], 503);
        }

        $guardado = Cache::get('bso-youtube-'.sha1(mb_strtolower($consulta)));
        $resultado = is_array($guardado) ? $guardado : null;
        if ($resultado === null) {
            try {
                // Primero un vídeo largo (el álbum entero) que se pueda incrustar; si no hay, cualquier vídeo incrustable.
                foreach (['long', 'any'] as $duracion) {
                    $respuesta = Http::withHeaders(['x-goog-api-key' => $clave])->withoutRedirecting()->connectTimeout(5)->timeout(10)
                        ->get('https://www.googleapis.com/youtube/v3/search', [
                            'part' => 'snippet', 'type' => 'video', 'q' => $consulta.' full soundtrack', 'maxResults' => 1,
                            'videoEmbeddable' => 'true', 'videoSyndicated' => 'true', 'videoDuration' => $duracion, 'safeSearch' => 'moderate',
                        ]);
                    if (! $respuesta->successful()) {
                        return response()->json(['error' => 'YouTube no está disponible ahora mismo. Prueba de nuevo en un rato.'], 502);
                    }
                    $item = $respuesta->object()->items[0] ?? null;
                    $id = $item->id->videoId ?? null;
                    if (is_string($id) && preg_match('/\A[A-Za-z0-9_-]{6,64}\z/', $id) === 1) {
                        $resultado = ['tipo' => 'video', 'id' => $id, 'titulo' => is_string($item->snippet->title ?? null) ? $item->snippet->title : ''];
                        break;
                    }
                }
            } catch (ConnectionException) {
                return response()->json(['error' => 'YouTube no está disponible ahora mismo. Prueba de nuevo en un rato.'], 502);
            }
            if ($resultado === null) {
                return response()->json(['error' => 'No hemos encontrado esa banda sonora completa en YouTube.'], 404);
            }
            Cache::put('bso-youtube-'.sha1(mb_strtolower($consulta)), $resultado, now()->addDay());
        }

        return response()->json($resultado);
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
