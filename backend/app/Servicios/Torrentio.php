<?php

namespace App\Servicios;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;

class Torrentio
{
    public const PROVEEDORES = [
        'mejortorrent', 'wolfmax4k', 'cinecalidad', 'elitetorrent',
        'yts', 'eztv', 'thepiratebay', '1337x', 'torrentgalaxy', 'magnetdl', 'besttorrents',
    ];

    // Webs de España (Cinecalidad no: es latinoamericana).
    private const PROVEEDORES_ESPANA = ['mejortorrent', 'wolfmax4k', 'elitetorrent'];

    private const PROVEEDORES_ANIME = ['nyaa', 'eztv', '1337x'];

    public function buscar(string $tipo, int|string $id, string $nombre, ?int $temporada = null, ?int $episodio = null, bool $anime = false): array
    {
        if ($anime) {
            $kitsu = is_string($id) && preg_match('/\A[1-9][0-9]{0,11}\z/', $id) ? $id : null;
            $tipo = 'serie';
        } else {
            $kitsu = null;
            $imdb = $this->imdbDesdeTmdb($tipo, $id) ?? $this->imdbId($tipo, $nombre);
        }

        if (($anime && $kitsu === null) || (! $anime && $imdb === null)) {
            return ['estado' => $anime ? 'respuesta_invalida' : 'sin_id_imdb', 'resultados' => []];
        }

        if ($tipo === 'serie' && ($temporada === null || $episodio === null)) {
            return ['estado' => 'respuesta_invalida', 'resultados' => []];
        }

        // «language=spanish» hace que Torrentio ponga primero los lanzamientos con audio en español.
        $filtroProveedores = $anime ? '' : '/providers='.implode(',', self::PROVEEDORES).'|language=spanish';
        // Torrentio identifica un episodio como «ttID:temporada:episodio» (y en anime «kitsu:ID:episodio»).
        $idTorrentio = $anime ? 'kitsu:'.$kitsu.':'.$episodio : ($tipo === 'serie' ? $imdb.':'.$temporada.':'.$episodio : $imdb);
        $ruta = $tipo === 'pelicula'
            ? '/stream/movie/'.$idTorrentio.'.json'
            : '/stream/series/'.$idTorrentio.'.json';

        try {
            $respuesta = Http::acceptJson()->withHeaders(['User-Agent' => 'TFlix/1.0'])->withoutRedirecting()->connectTimeout(5)->timeout(12)
                ->get('https://torrentio.strem.fun'.$filtroProveedores.$ruta);
        } catch (ConnectionException) {
            return ['estado' => 'no_disponible', 'resultados' => []];
        }

        $datos = $respuesta->json();
        if (! $respuesta->successful() || ! is_array($datos) || ! is_array($datos['streams'] ?? null)
            || ! array_is_list($datos['streams']) || count($datos['streams']) > 500) {
            return ['estado' => 'respuesta_invalida', 'resultados' => []];
        }

        $resultados = [];
        $vistos = [];
        foreach ($datos['streams'] as $stream) {
            $fila = $this->normalizar($stream);
            if ($fila === null) {
                continue;
            }
            $clave = $fila['info_hash'].':'.($fila['file_index'] ?? '*');
            if (isset($vistos[$clave])) {
                continue;
            }
            $vistos[$clave] = true;
            $resultados[] = $fila;
        }

        return ['estado' => 'ok', 'resultados' => $resultados];
    }

    /**
     * ID de IMDb a partir del ID de TMDB (fiable con títulos traducidos). Null si no hay clave o TMDB no lo da;
     * entonces se intenta por nombre en Cinemeta, que solo acierta si el título coincide con el original en inglés.
     */
    public function imdbDesdeTmdb(string $tipo, int|string $id): ?string
    {
        $clave = config('services.tmdb.key');
        if (! is_string($clave) || trim($clave) === '' || ! in_array($tipo, ['pelicula', 'serie'], true)
            || ! preg_match('/\A[1-9][0-9]{0,11}\z/', (string) $id)) {
            return null;
        }

        try {
            $respuesta = Http::acceptJson()->withoutRedirecting()->connectTimeout(5)->timeout(10)
                ->get('https://api.themoviedb.org/3/'.($tipo === 'pelicula' ? 'movie' : 'tv').'/'.$id.'/external_ids', ['api_key' => $clave]);
        } catch (ConnectionException) {
            return null;
        }

        $imdb = $respuesta->successful() ? $respuesta->json('imdb_id') : null;

        return is_string($imdb) && preg_match('/\Att[0-9]{7,12}\z/', $imdb) ? $imdb : null;
    }

    private function imdbId(string $tipo, string $nombre): ?string
    {
        $prefijo = match ($tipo) {
            'pelicula' => 'movie',
            'serie' => 'series',
            default => null,
        };
        if ($prefijo === null || trim($nombre) === '') {
            return null;
        }

        try {
            $respuesta = Http::acceptJson()->withHeaders(['User-Agent' => 'TFlix/1.0'])->withoutRedirecting()->connectTimeout(5)->timeout(12)
                ->get('https://v3-cinemeta.strem.io/catalog/'.$prefijo.'/top/search='.rawurlencode(trim($nombre)).'.json');
        } catch (ConnectionException) {
            return null;
        }

        $metas = $respuesta->json('metas');
        if (! $respuesta->successful() || ! is_array($metas) || ! array_is_list($metas) || count($metas) > 100) {
            return null;
        }
        $normalizarTitulo = fn ($valor) => preg_replace('/[^\pL\pN]+/u', ' ', mb_strtolower(trim($valor)));
        $buscado = $normalizarTitulo($nombre);
        foreach ($metas as $meta) {
            if (! is_array($meta) || ($meta['type'] ?? null) !== $prefijo) {
                continue;
            }
            $titulo = $tipo === 'pelicula' ? ($meta['name'] ?? $meta['title'] ?? null) : ($meta['name'] ?? null);
            $imdb = $meta['imdb_id'] ?? $meta['id'] ?? null;
            if (is_string($titulo) && $normalizarTitulo($titulo) === $buscado
                && is_string($imdb) && preg_match('/\Att[0-9]{7,12}\z/', $imdb)) {
                return $imdb;
            }
        }

        return null;
    }

    private function normalizar(mixed $stream): ?array
    {
        if (! is_array($stream) || ! is_string($stream['infoHash'] ?? null)
            || ! preg_match('/\A[a-f0-9]{40}\z/i', $stream['infoHash'])) {
            return null;
        }

        $fileIndex = $stream['fileIdx'] ?? null;
        if ($fileIndex !== null && (! is_int($fileIndex) || $fileIndex < 0 || $fileIndex > 9999)) {
            return null;
        }

        $titulo = is_string($stream['title'] ?? null) ? trim($stream['title']) : '';
        $nombreOrigen = is_string($stream['name'] ?? null) ? trim($stream['name']) : '';
        $textoCompleto = $titulo !== '' ? $titulo : $nombreOrigen;
        $lineas = preg_split('/\R/u', $textoCompleto) ?: [];
        $nombre = '';
        foreach ($lineas as $linea) {
            if (trim($linea) !== '') {
                $nombre = trim($linea);
                break;
            }
        }
        if ($nombre === '' || mb_strlen($textoCompleto) > 1000
            || preg_match('~[\x00-\x08\x0b\x0c\x0e-\x1f\x7f]|https?://|magnet:|(?:passkey|token|api[_ -]?key|authorization)\s*[:=]~i', $textoCompleto)) {
            return null;
        }

        $proveedor = $this->proveedor($nombreOrigen.' '.$textoCompleto);
        $esPack = preg_match('/s0?\d+\s*[-–~]\s*s?0?\d+|seasons?\s+\d+\s*[-–~]\s*\d+|all\s*seasons|complete\s+(collection|series)/i', $textoCompleto) === 1;
        $patron = fn ($expresion) => preg_match('/(?<![\pL\pN])(?:'.$expresion.')(?![\pL\pN])/iu', $textoCompleto) === 1;
        // «Seguro»: el nombre dice castellano o viene de una web de España; solo con la bandera 🇪🇸 puede ser un multiaudio.
        $castellanoSeguro = $patron('castellano|espa[nñ]ol|espanol|spanish\s+castilian') || in_array(strtolower($proveedor), self::PROVEEDORES_ESPANA, true);
        $idioma = $castellanoSeguro || str_contains($textoCompleto, '🇪🇸')
            ? 'castellano'
            : (str_contains($textoCompleto, '🇲🇽') || str_contains($textoCompleto, '🇦🇷') || $patron('latino(?:americano)?|espa[nñ]ol[ ._-]*latino|dual[ ._-]*lat|lat') ? 'latino' : 'desconocido');

        $calidad = 'desconocida';
        foreach (['2160p', '1080p', '720p', '480p'] as $valor) {
            if ($patron($valor)) {
                $calidad = $valor;
                break;
            }
        }

        $semillas = null;
        if (preg_match('/(?:👤|seeders?\s*:?)\s*([0-9][0-9,.]*)/iu', $textoCompleto, $coincidencia)) {
            $numero = (int) preg_replace('/[^0-9]/', '', $coincidencia[1]);
            $semillas = $numero >= 0 ? $numero : null;
        }

        $tamano = is_int($stream['behaviorHints']['videoSize'] ?? null) && $stream['behaviorHints']['videoSize'] >= 0
            ? $stream['behaviorHints']['videoSize'] : $this->tamanoDesdeTitulo($textoCompleto);

        return [
            'info_hash' => strtolower($stream['infoHash']),
            'file_index' => $esPack ? null : $fileIndex,
            'es_pack' => $esPack,
            'proveedor' => $proveedor,
            'nombre' => $nombre,
            'idioma' => $idioma,
            'castellano_seguro' => $castellanoSeguro && $idioma === 'castellano',
            'calidad' => $calidad,
            'tamano' => $tamano,
            'semillas' => $semillas,
        ];
    }

    private function proveedor(string $texto): string
    {
        if (preg_match('/⚙️\s*([^\r\n]+)/u', $texto, $coincidencia)) {
            $indicado = trim($coincidencia[1]);
            if ($indicado !== '' && mb_strlen($indicado) <= 80
                && ! preg_match('~https?://|magnet:|(?:passkey|token|api[_ -]?key|authorization)\s*[:=]~i', $indicado)) {
                return $indicado;
            }
        }
        foreach (array_merge(self::PROVEEDORES, self::PROVEEDORES_ANIME) as $proveedor) {
            if (stripos($texto, $proveedor) !== false) {
                return $proveedor;
            }
        }

        return 'Torrentio';
    }

    private function tamanoDesdeTitulo(string $texto): ?int
    {
        if (! preg_match('/💾\s*([0-9]+(?:[.,][0-9]+)?)\s*(B|KB|MB|GB|TB)\b/i', $texto, $coincidencia)) {
            return null;
        }

        $potencia = ['B' => 0, 'KB' => 1, 'MB' => 2, 'GB' => 3, 'TB' => 4][strtoupper($coincidencia[2])];
        $tamano = (float) str_replace(',', '.', $coincidencia[1]) * (1024 ** $potencia);

        return is_finite($tamano) && $tamano <= PHP_INT_MAX ? (int) round($tamano) : null;
    }
}
