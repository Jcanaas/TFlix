<?php

namespace App\Servicios;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

/**
 * Subtítulos a través de los addons públicos de Stremio (mismo catálogo de OpenSubtitles, sin clave ni cuota).
 * Necesita el ID ya resuelto: IMDb (películas y series, vía TMDB) o Kitsu (anime).
 */
class SubtitulosStremio
{
    private const ADDON = 'https://opensubtitles-v3.strem.io/subtitles';

    private const ADDON_KITSU = 'https://anime-kitsu.strem.fun/subtitles';

    public function __construct(private OpenSubtitles $opensubtitles, private Torrentio $torrentio) {}

    /**
     * @param  array{tipo: string, id: string, nombre: string, temporada?: ?int, episodio?: ?int, release?: string, anio?: ?int}  $datos
     * @return array{estado: string, resultados: list<array<string, mixed>>}
     */
    public function buscar(array $datos): array
    {
        $ruta = $this->ruta($datos);
        if ($ruta === null) {
            return ['estado' => 'sin_id', 'resultados' => []];
        }

        try {
            // El addon de Kitsu responde con una redirección (307) al de OpenSubtitles: hay que seguirla.
            $respuesta = Http::acceptJson()->connectTimeout(5)->timeout(12)->withHeaders(['User-Agent' => 'TFlix v1.0'])->get($ruta);
        } catch (ConnectionException) {
            return ['estado' => 'no_disponible', 'resultados' => []];
        }
        $filas = $respuesta->json('subtitles');
        if (! $respuesta->successful() || ! is_array($filas) || ! array_is_list($filas)) {
            return ['estado' => 'no_disponible', 'resultados' => []];
        }

        $resultados = [];
        foreach ($filas as $fila) {
            $url = is_array($fila) ? ($fila['url'] ?? null) : null;
            $lang = is_array($fila) ? strtolower((string) ($fila['lang'] ?? '')) : '';
            if (! is_string($url) || ! $this->urlSegura($url) || ! in_array($lang, ['spa', 'spn', 'spl'], true)) {
                continue;
            }
            $release = (string) ($fila['movieReleaseName'] ?? $fila['subtitleFileName'] ?? '');
            $release = mb_substr(trim((string) preg_replace('/\s+/', ' ', (string) preg_replace('/<[^>]*>|[\x00-\x1f\x7f]/u', ' ', $release))), 0, 120);
            // El catálogo etiqueta mal a veces: bajo «1x01» aparecen subtítulos cuyo nombre es de otro episodio («S03E19») o de otra serie.
            // Si el nombre trae un marcador de episodio que no es el pedido, se descarta; si trae el pedido, el subtítulo es «seguro»
            // (en películas, lo es si el nombre lleva el año).
            $marca = $this->marcaEpisodio($release);
            if ($datos['tipo'] !== 'pelicula' && $marca !== null && ($marca[1] !== (int) ($datos['episodio'] ?? 1) || ($datos['tipo'] === 'serie' && $marca[0] !== null && $marca[0] !== (int) ($datos['temporada'] ?? 1)))) {
                continue;
            }
            $seguro = $datos['tipo'] === 'pelicula'
                ? isset($datos['anio']) && str_contains($release, (string) $datos['anio'])
                : $marca !== null;
            $latino = $lang === 'spl' || (bool) preg_match('/latino|latam|\blat\b/i', $release);
            // ID opaco: el navegador nunca manda una URL, solo este código, y el servidor la recuerda unas horas.
            $codigo = 's'.substr(sha1($url), 0, 16);
            Cache::put('stremio.url.'.$codigo, $url, now()->addHours(6));
            $resultados[$codigo] = [
                'id' => $codigo, 'idioma' => $latino ? 'latino' : 'castellano', 'release' => $release === '' ? 'Sin nombre' : $release,
                'descargas' => 0, 'confiable' => false, 'oidos' => false, 'ia' => false,
                'afinidad' => $this->opensubtitles->afinidad($release, (string) ($datos['release'] ?? '')),
                'puntos' => $latino ? -60 : 0, 'seguro' => $seguro,
            ];
        }
        $resultados = array_values($resultados);
        usort($resultados, fn ($a, $b) => [$a['idioma'] === 'latino' ? 1 : 0, $a['seguro'] ? 0 : 1, $b['afinidad'], $a['id']] <=> [$b['idioma'] === 'latino' ? 1 : 0, $b['seguro'] ? 0 : 1, $a['afinidad'], $b['id']]);

        return ['estado' => 'ok', 'resultados' => array_slice($resultados, 0, 8)];
    }

    /** @return array{estado: string, vtt: ?string, mensaje: ?string} */
    public function descargar(string $codigo): array
    {
        if (is_string($guardado = Cache::get('stremio.vtt.'.$codigo))) {
            return ['estado' => 'ok', 'vtt' => $guardado, 'mensaje' => null];
        }
        $url = Cache::get('stremio.url.'.$codigo);
        if (! is_string($url) || ! $this->urlSegura($url)) {
            return ['estado' => 'caducado', 'vtt' => null, 'mensaje' => 'La búsqueda caducó: vuelve a buscar los subtítulos.'];
        }

        try {
            $fichero = Http::connectTimeout(5)->timeout(20)->withHeaders(['User-Agent' => 'TFlix v1.0'])->get($url);
        } catch (ConnectionException) {
            return ['estado' => 'no_disponible', 'vtt' => null, 'mensaje' => null];
        }
        $cuerpo = $fichero->body();
        if (str_starts_with($cuerpo, "\x1f\x8b") && ($descomprimido = @gzdecode($cuerpo)) !== false) {
            $cuerpo = $descomprimido;   // por si algún host lo sirve comprimido
        }
        if (! $fichero->successful() || strlen($cuerpo) > 1048576 || ($vtt = $this->opensubtitles->srtAWebVtt($cuerpo)) === null) {
            return ['estado' => 'no_disponible', 'vtt' => null, 'mensaje' => null];
        }
        Cache::put('stremio.vtt.'.$codigo, $vtt, now()->addDays(7));

        return ['estado' => 'ok', 'vtt' => $vtt, 'mensaje' => null];
    }

    private function ruta(array $datos): ?string
    {
        $episodio = (int) ($datos['episodio'] ?? 1);
        if ($datos['tipo'] === 'anime') {
            return preg_match('/\A[1-9][0-9]{0,11}\z/', $datos['id']) ? self::ADDON_KITSU.'/series/kitsu:'.$datos['id'].':'.$episodio.'.json' : null;
        }
        $imdb = $this->torrentio->imdbDesdeTmdb($datos['tipo'], $datos['id']);
        if ($imdb === null) {
            return null;
        }

        return $datos['tipo'] === 'pelicula'
            ? self::ADDON.'/movie/'.$imdb.'.json'
            : self::ADDON.'/series/'.$imdb.':'.(int) ($datos['temporada'] ?? 1).':'.$episodio.'.json';
    }

    /** Marcador de episodio en un nombre de lanzamiento: [temporada|null, episodio] para «S01E02», «1x02» o «1x02-03»; null si no hay. */
    private function marcaEpisodio(string $nombre): ?array
    {
        if (preg_match('/(?<![a-z0-9])s(\d{1,2})[ ._-]?e(\d{1,3})(?!\d)/i', $nombre, $m) || preg_match('/(?<![a-z0-9])(\d{1,2})x(\d{2,3})(?!\d)/i', $nombre, $m)) {
            return [(int) $m[1], (int) $m[2]];
        }
        if (preg_match('/(?<![a-z0-9])(?:ep?|episodio|episode|cap(?:itulo)?)[ ._-]?(\d{1,3})(?!\d)/i', $nombre, $m)) {
            return [null, (int) $m[1]];
        }

        return null;
    }

    /** Solo se descarga de los servidores de subtítulos de Stremio (https, sin usuario ni puerto). */
    private function urlSegura(string $url): bool
    {
        $partes = parse_url($url);

        return is_array($partes) && ($partes['scheme'] ?? null) === 'https' && is_string($partes['host'] ?? null)
            && preg_match('/\Asubs[0-9]*\.strem\.io\z/i', $partes['host']) === 1 && ! isset($partes['user'], $partes['port']);
    }
}
