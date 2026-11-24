<?php

namespace App\Servicios;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

/** Cliente mínimo de la API REST de OpenSubtitles.com (buscar y descargar subtítulos en WebVTT). */
class OpenSubtitles
{
    private const BASE = 'https://api.opensubtitles.com/api/v1';

    public function disponible(): bool
    {
        $clave = config('services.opensubtitles.key');

        return is_string($clave) && trim($clave) !== '';
    }

    /**
     * Subtítulos en español de una película, episodio o anime, de mejor a peor.
     *
     * @param  array{tipo: string, id: string, nombre: string, temporada?: ?int, episodio?: ?int, release?: string, anio?: ?int}  $datos
     * @return array{estado: string, resultados: list<array<string, mixed>>}
     */
    public function buscar(array $datos): array
    {
        if (! $this->disponible()) {
            return ['estado' => 'sin_configurar', 'resultados' => []];
        }

        // La API pide los parámetros en minúsculas, ordenados y sin ceros a la izquierda para no redirigir (y cachear mejor).
        $parametros = ['languages' => 'es'];
        if ($datos['tipo'] === 'pelicula') {
            $parametros += ['tmdb_id' => (int) $datos['id'], 'type' => 'movie'];
        } elseif ($datos['tipo'] === 'serie') {
            $parametros += ['episode_number' => (int) ($datos['episodio'] ?? 1), 'parent_tmdb_id' => (int) $datos['id'], 'season_number' => (int) ($datos['temporada'] ?? 1), 'type' => 'episode'];
        } else {
            // Anime (Kitsu): no hay ID de TMDB; se busca por nombre y número de episodio (mejor esfuerzo).
            $parametros += ['episode_number' => (int) ($datos['episodio'] ?? 1), 'query' => mb_strtolower(trim($datos['nombre'])), 'type' => 'episode'];
            if (isset($datos['anio'])) {
                $parametros['year'] = (int) $datos['anio'];   // hay varias series con el mismo nombre («Monster» 2004, 2016, 2017)
            }
        }
        ksort($parametros);

        try {
            $respuesta = $this->cliente()->get(self::BASE.'/subtitles', $parametros);
        } catch (ConnectionException) {
            return ['estado' => 'no_disponible', 'resultados' => []];
        }
        $filas = $respuesta->json('data');
        if (in_array($respuesta->status(), [401, 403], true)) {
            return ['estado' => 'credenciales_invalidas', 'resultados' => []];
        }
        if (! $respuesta->successful() || ! is_array($filas) || ! array_is_list($filas)) {
            return ['estado' => 'no_disponible', 'resultados' => []];
        }

        $resultados = [];
        foreach ($filas as $fila) {
            $atributos = is_array($fila) ? ($fila['attributes'] ?? null) : null;
            $archivo = is_array($atributos) ? ($atributos['files'][0] ?? null) : null;
            $idioma = is_array($atributos) ? ($atributos['language'] ?? null) : null;
            if (! is_array($archivo) || ! is_int($archivo['file_id'] ?? null) || $archivo['file_id'] < 1
                || ! is_string($idioma) || ! str_starts_with(strtolower($idioma), 'es')) {
                continue;
            }
            $release = is_string($atributos['release'] ?? null) && trim($atributos['release']) !== '' ? $atributos['release'] : ($archivo['file_name'] ?? '');
            $release = mb_substr(trim((string) preg_replace('/\s+/', ' ', (string) preg_replace('/<[^>]*>|[\x00-\x1f\x7f]/u', ' ', (string) $release))), 0, 120);
            if (($atributos['machine_translated'] ?? false) === true) {
                continue;
            }
            // Anime: la búsqueda es por texto y mezcla series («Monster Girl Doctor», «Super Monsters»): la serie debe llamarse como la buscada.
            if ($datos['tipo'] === 'anime' && ! $this->mismaSerie((string) ($atributos['feature_details']['parent_title'] ?? $atributos['feature_details']['title'] ?? ''), $datos['nombre'])) {
                continue;
            }
            $descargas = is_int($atributos['download_count'] ?? null) ? $atributos['download_count'] : 0;
            $confiable = ($atributos['from_trusted'] ?? false) === true;
            $oidos = ($atributos['hearing_impaired'] ?? false) === true;
            $ia = ($atributos['ai_translated'] ?? false) === true;
            $latino = (bool) preg_match('/latino|latam|\blat\b|es-?(419|mx|ar)\b/i', $idioma.' '.$release);
            $resultados[] = [
                'id' => $archivo['file_id'], 'idioma' => $latino ? 'latino' : 'castellano', 'release' => $release,
                'descargas' => $descargas, 'confiable' => $confiable, 'oidos' => $oidos, 'ia' => $ia,
                'afinidad' => $this->afinidad($release, (string) ($datos['release'] ?? '')),
                'puntos' => ($confiable ? 30 : 0) + ($oidos ? -20 : 0) + ($ia ? -40 : 0) + ($latino ? -60 : 0) + (int) (10 * log10(1 + $descargas)),
            ];
        }
        // Castellano antes que latino; dentro de cada grupo, primero lo que más se parece a la fuente que se está viendo (mismo
        // lanzamiento = mismo sincronismo) y luego la calidad.
        usort($resultados, fn ($a, $b) => [$a['idioma'] === 'latino' ? 1 : 0, $b['afinidad'], $b['puntos'], $a['id']] <=> [$b['idioma'] === 'latino' ? 1 : 0, $a['afinidad'], $a['puntos'], $b['id']]);

        return ['estado' => 'ok', 'resultados' => array_slice($resultados, 0, 8)];
    }

    /**
     * Subtítulo en WebVTT. Cada descarga gasta cuota (5 al día por IP sin cuenta), así que se guarda en caché una semana.
     *
     * @return array{estado: string, vtt: ?string, mensaje: ?string}
     */
    public function descargar(int $archivo): array
    {
        if (! $this->disponible()) {
            return ['estado' => 'sin_configurar', 'vtt' => null, 'mensaje' => null];
        }
        $clave = 'opensubtitles.vtt.'.$archivo;
        if (is_string($guardado = Cache::get($clave))) {
            return ['estado' => 'ok', 'vtt' => $guardado, 'mensaje' => null];
        }

        try {
            $cabeceras = $this->cabeceras();
            $respuesta = $this->cliente($cabeceras)->post(self::BASE.'/download', ['file_id' => $archivo, 'sub_format' => 'srt']);
            if ($respuesta->status() === 406 || ($respuesta->json('remaining') === 0 && ! $respuesta->successful())) {
                return ['estado' => 'cuota', 'vtt' => null, 'mensaje' => $this->mensajeCuota($respuesta->json('message'))];
            }
            if (in_array($respuesta->status(), [401, 403], true)) {
                Cache::forget('opensubtitles.token');

                return ['estado' => 'credenciales_invalidas', 'vtt' => null, 'mensaje' => null];
            }
            $enlace = $respuesta->json('link');
            if (! $respuesta->successful() || ! is_string($enlace) || ! $this->enlaceSeguro($enlace)) {
                return ['estado' => 'no_disponible', 'vtt' => null, 'mensaje' => null];
            }
            $fichero = Http::connectTimeout(5)->timeout(20)->withHeaders(['User-Agent' => $this->agente()])->get($enlace);
        } catch (ConnectionException) {
            return ['estado' => 'no_disponible', 'vtt' => null, 'mensaje' => null];
        }
        if (! $fichero->successful() || strlen($fichero->body()) > 1048576) {
            return ['estado' => 'no_disponible', 'vtt' => null, 'mensaje' => null];
        }
        $vtt = $this->srtAWebVtt($fichero->body());
        if ($vtt === null) {
            return ['estado' => 'no_disponible', 'vtt' => null, 'mensaje' => null];
        }
        Cache::put($clave, $vtt, now()->addDays(7));

        return ['estado' => 'ok', 'vtt' => $vtt, 'mensaje' => null];
    }

    /** SRT → WebVTT: cabecera, comas por puntos en los tiempos, sin índices, etiquetas solo <i>, <b>, <u>. Null si no hay ni un cue. */
    public function srtAWebVtt(string $srt): ?string
    {
        if (! mb_check_encoding($srt, 'UTF-8')) {
            $srt = mb_convert_encoding($srt, 'UTF-8', 'Windows-1252');
        }
        $srt = preg_replace('/\A\xEF\xBB\xBF/', '', $srt) ?? $srt;
        $srt = str_replace(["\r\n", "\r"], "\n", $srt);
        $cues = [];
        foreach (preg_split('/\n{2,}/', trim($srt)) ?: [] as $bloque) {
            $lineas = explode("\n", trim($bloque));
            $i = 0;
            if (isset($lineas[0]) && preg_match('/\A\d+\z/', trim($lineas[0]))) {
                $i = 1;
            }
            if (! isset($lineas[$i]) || ! preg_match('/\A(\d{1,2}:\d{2}:\d{2})[,.](\d{1,3})\s*-->\s*(\d{1,2}:\d{2}:\d{2})[,.](\d{1,3})/', trim($lineas[$i]), $m)) {
                continue;
            }
            $texto = implode("\n", array_slice($lineas, $i + 1));
            $texto = preg_replace('#<(script|style)\b.*?</\1>#is', '', $texto) ?? $texto;                // sin contenido activo
            $texto = preg_replace('/\{\\\\[^}]*\}/', '', $texto) ?? $texto;                         // {\an8} y similares
            $texto = preg_replace('/<(?!\/?[ibu]>)[^>]*>/i', '', $texto) ?? $texto;                  // solo <i>, <b>, <u>
            $texto = preg_replace('/[\x00-\x08\x0b\x0c\x0e-\x1f\x7f]/', '', $texto) ?? $texto;
            $texto = trim(str_replace('-->', '->', $texto));
            if ($texto === '') {
                continue;
            }
            $cues[] = $m[1].'.'.str_pad($m[2], 3, '0').' --> '.$m[3].'.'.str_pad($m[4], 3, '0')."\n".$texto;
        }

        return $cues === [] ? null : "WEBVTT\n\n".implode("\n\n", $cues)."\n";
    }

    /** El título de la serie del subtítulo es el buscado (palabras completas y en el mismo orden, sin otras de más al principio). */
    private function mismaSerie(string $titulo, string $buscado): bool
    {
        $normalizar = fn (string $t) => trim((string) preg_replace('/[^a-z0-9]+/', ' ', strtolower((string) preg_replace('/\p{Mn}/u', '', (string) \Normalizer::normalize($t, \Normalizer::FORM_D)))));

        return $normalizar($titulo) === $normalizar($buscado);
    }

    /** Parecido entre dos nombres de lanzamiento (0–100): palabras en común sobre las de la fuente que se está viendo. */
    public function afinidad(string $release, string $fuente): int
    {
        $palabras = fn (string $t) => array_values(array_unique(array_filter(
            preg_split('/[^a-z0-9]+/', strtolower($t)) ?: [], fn ($p) => strlen($p) >= 3,
        )));
        $mias = $palabras($fuente);
        if ($mias === []) {
            return 0;
        }

        return (int) round(100 * count(array_intersect($mias, $palabras($release))) / count($mias));
    }

    private function enlaceSeguro(string $enlace): bool
    {
        $partes = parse_url($enlace);

        return is_array($partes) && ($partes['scheme'] ?? null) === 'https' && is_string($partes['host'] ?? null)
            && preg_match('/(?:\A|\.)opensubtitles\.(?:com|org)\z/i', $partes['host']) === 1 && ! isset($partes['user'], $partes['port']);
    }

    private function mensajeCuota(mixed $mensaje): string
    {
        $texto = is_string($mensaje) ? preg_replace('/[^\p{L}\p{N}\s().,:\-]/u', '', $mensaje) : '';

        return 'Se agotó la cuota diaria de descargas de OpenSubtitles.'.($texto ? ' '.trim($texto) : '');
    }

    private function agente(): string
    {
        return 'TFlix v1.0';
    }

    /** @return array<string, string> */
    private function cabeceras(): array
    {
        $cabeceras = ['Api-Key' => (string) config('services.opensubtitles.key')];
        if (($token = $this->token()) !== null) {
            $cabeceras['Authorization'] = 'Bearer '.$token;
        }

        return $cabeceras;
    }

    private function cliente(?array $cabeceras = null): PendingRequest
    {
        return Http::acceptJson()->asJson()->connectTimeout(5)->timeout(15)
            ->withHeaders(($cabeceras ?? ['Api-Key' => (string) config('services.opensubtitles.key')]) + ['User-Agent' => $this->agente()]);
    }

    /** Token de la cuenta (si hay usuario y contraseña). El inicio de sesión es «caro» y está limitado: se guarda 20 h y un fallo 15 min. */
    private function token(): ?string
    {
        $usuario = config('services.opensubtitles.usuario');
        $password = config('services.opensubtitles.password');
        if (! is_string($usuario) || $usuario === '' || ! is_string($password) || $password === '' || Cache::has('opensubtitles.login_fallido')) {
            return null;
        }

        return Cache::remember('opensubtitles.token', now()->addHours(20), function () use ($usuario, $password) {
            try {
                $respuesta = $this->cliente()->post(self::BASE.'/login', ['username' => $usuario, 'password' => $password]);
            } catch (ConnectionException) {
                return null;
            }
            $token = $respuesta->json('token');
            if (! $respuesta->successful() || ! is_string($token) || $token === '') {
                Cache::put('opensubtitles.login_fallido', true, now()->addMinutes(15));

                return null;
            }

            return $token;
        });
    }
}
