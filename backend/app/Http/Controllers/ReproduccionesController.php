<?php

namespace App\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Psr\Http\Message\StreamInterface;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

class ReproduccionesController extends Controller
{
    private const MOTOR = 'http://127.0.0.1:43127';

    // Plazo del hueco de reproducción en la sesión: supera en un minuto el TTL del motor para que
    // un navegador que pierda el id (pestaña cerrada durante el arranque) pueda recuperar el hueco solo.
    private const CADUCIDAD_HUECO = 360;

    // Mensajes comprensibles para cada fallo de arranque: no se exponen detalles internos del motor.
    private const MENSAJE_NO_DISPONIBLE = 'La reproducción no está disponible ahora mismo: el servicio de streaming está detenido o sin configurar.';

    private function error(int $codigo = 502, string $mensaje = 'No se pudo completar la reproducción.')
    {
        return response()->json(['error' => $mensaje], $codigo)->header('Cache-Control', 'no-store');
    }

    private function disponible(): bool
    {
        return in_array(config('session.driver'), ['file', 'database', 'array'], true)
            && is_string(config('services.streaming.secret'))
            && preg_match('/\A[a-f0-9]{64,128}\z/', config('services.streaming.secret')) === 1;
    }

    private function trackers(): ?array
    {
        $valor = config('services.streaming.trackers');
        if (! is_string($valor) || trim($valor) === '') {
            return [];
        }
        $trackers = array_values(array_unique(array_filter(array_map('trim', explode(',', $valor)))));
        if (count($trackers) > 20) {
            return null;
        }
        foreach ($trackers as $tracker) {
            $partes = parse_url($tracker);
            if (! is_array($partes) || ! in_array($partes['scheme'] ?? null, ['udp', 'http', 'https', 'ws', 'wss'], true)
                || ! is_string($partes['host'] ?? null) || ! preg_match('/\A[a-z0-9-]+(?:\.[a-z0-9-]+)+\z/i', $partes['host'])
                || isset($partes['user']) || isset($partes['pass']) || isset($partes['query']) || isset($partes['fragment'])
                || (isset($partes['port']) && ($partes['port'] < 1 || $partes['port'] > 65535))) {
                return null;
            }
        }

        return $trackers;
    }

    private function motor()
    {
        return Http::withToken(config('services.streaming.secret'))->withoutRedirecting()
            ->connectTimeout(5)->timeout(35)->withOptions(['stream' => true, 'proxy' => '']);
    }

    private function propia(Request $peticion, string $id): bool
    {
        return preg_match('/\A[a-f0-9]{64}\z/', $id) === 1
            && in_array($id, $peticion->session()->get('reproducciones', []), true);
    }

    public function crear(Request $peticion)
    {
        if (! $this->disponible()) {
            return $this->error(503, self::MENSAJE_NO_DISPONIBLE);
        }
        $datos = $peticion->all();
        if (array_keys($datos) !== ['referencia'] || ! is_string($datos['referencia']) || ! preg_match('/\A[a-f0-9]{64}\z/', $datos['referencia'])) {
            return $this->error(422, 'La solicitud de reproducción no es válida; busca las fuentes de nuevo.');
        }
        $fuente = $peticion->session()->get('fuentes_reproduccion.'.$datos['referencia']);
        if (! is_array($fuente) || ! is_int($fuente['caduca'] ?? null) || $fuente['caduca'] <= time()) {
            return $this->error(404, 'Esta fuente ya no está disponible; busca las fuentes de nuevo y elige otra.');
        }
        if ($peticion->session()->get('reproducciones', []) !== []) {
            $propias = $peticion->session()->get('reproducciones', []);
            $caduca = $peticion->session()->get('reproduccion_caduca');
            if (! is_int($caduca) || $caduca <= time()) {
                // Hueco caducado: el navegador perdió el id al cerrarse durante el arranque.
                // Se libera el hueco y se pide al motor que destruya la sesión olvidada.
                foreach ($propias as $olvidada) {
                    try {
                        $this->motor()->timeout(5)->delete(self::MOTOR.'/sesiones/'.$olvidada);
                    } catch (Throwable) {
                        // El motor ya la caducó por su propio TTL o no está disponible.
                    }
                }
                $propias = [];
                $peticion->session()->put('reproducciones', $propias);
            }
            if ($propias !== []) {
                return $this->error(409, 'Ya hay una reproducción en marcha en esta sesión; detén la anterior primero.');
            }
        }
        $infoHash = $fuente['info_hash'] ?? null;
        $fileIndex = $fuente['file_index'] ?? null;
        $episode = $fuente['episode'] ?? null;
        $nombre = $fuente['nombre'] ?? null;
        $trackers = $this->trackers();
        if (! is_string($infoHash) || ! preg_match('/\A[a-f0-9]{40}\z/', $infoHash)
            || ($fileIndex !== null && (! is_int($fileIndex) || $fileIndex < 0 || $fileIndex > 9999))
            || ($episode !== null && (! is_int($episode) || $episode < 0 || $episode > 9999))
            || ! is_string($nombre) || trim($nombre) === '' || mb_strlen($nombre) > 500
            || preg_match('/[\x00-\x1f\x7f]/', $nombre)) {
            return $this->error(404, 'Esta fuente ya no está disponible; busca las fuentes de nuevo y elige otra.');
        }
        if ($trackers === null || $trackers === []) {
            return $this->error(503, self::MENSAJE_NO_DISPONIBLE);
        }
        try {
            $magnet = 'magnet:?xt=urn:btih:'.$infoHash.'&dn='.rawurlencode($nombre);
            foreach ($trackers as $tracker) {
                $magnet .= '&tr='.rawurlencode($tracker);
            }
            $respuesta = $this->motor()->asJson()->post(self::MOTOR.'/sesiones', ['magnet' => $magnet, 'fileIdx' => $fileIndex, 'episode' => $episode]);
            if ($respuesta->status() !== 201) {
                return $this->error(in_array($respuesta->status(), [400, 413, 415, 429], true) ? $respuesta->status() : 502);
            }
            $datosMotor = $respuesta->json();
            $id = $datosMotor['id'] ?? null;
            if (! is_string($id) || ! preg_match('/\A[a-f0-9]{64}\z/', $id) || ($datosMotor['estado'] ?? null) !== 'preparando') {
                return $this->error();
            }
            $propias = $peticion->session()->get('reproducciones', []);
            $propias[] = $id;
            $peticion->session()->put('reproducciones', $propias);
            $peticion->session()->put('reproduccion_caduca', time() + self::CADUCIDAD_HUECO);

            return response()->json(['id' => $id, 'estado' => 'preparando'], 201)->header('Cache-Control', 'no-store');
        } catch (Throwable $error) {
            return $this->error();
        }
    }

    public function estado(Request $peticion, string $id)
    {
        if (! $this->disponible()) {
            return $this->error(503, self::MENSAJE_NO_DISPONIBLE);
        }
        if (! $this->propia($peticion, $id)) {
            return $this->error(404);
        }
        try {
            $respuesta = $this->motor()->get(self::MOTOR.'/sesiones/'.$id);
            if ($respuesta->status() !== 200) {
                return $this->error($respuesta->status() === 404 ? 404 : 502);
            }
            $datos = $respuesta->json();
            if (! is_array($datos) || ! in_array($datos['estado'] ?? null, ['preparando', 'listo', 'sin_video', 'error'], true)) {
                return $this->error();
            }
            $salida = ['estado' => $datos['estado']];
            foreach (['progreso', 'descargados', 'velocidad', 'pares'] as $campo) {
                if (! is_int($datos[$campo] ?? null) && ! is_float($datos[$campo] ?? null)) {
                    return $this->error();
                }
                $salida[$campo] = $datos[$campo];
            }
            if (! is_array($datos['videos'] ?? null) || ! array_is_list($datos['videos'])) {
                return $this->error();
            }
            $salida['videos'] = [];
            foreach ($datos['videos'] as $video) {
                if (! is_array($video) || ! is_int($video['indice'] ?? null) || $video['indice'] < 0 || ! is_int($video['tamano'] ?? null) || $video['tamano'] < 0 || ! in_array($video['tipo'] ?? null, ['video/mp4', 'video/webm', 'video/x-matroska', 'video/x-msvideo', 'video/quicktime'], true)) {
                    return $this->error();
                }
                $salida['videos'][] = array_intersect_key($video, array_flip(['indice', 'tamano', 'tipo']));
            }

            return response()->json($salida)->header('Cache-Control', 'no-store');
        } catch (Throwable $error) {
            return $this->error();
        }
    }

    public function eventos(Request $peticion, string $id)
    {
        if (! $this->disponible()) {
            return $this->error(503, self::MENSAJE_NO_DISPONIBLE);
        }
        if (! $this->propia($peticion, $id)) {
            return $this->error(404);
        }

        return response()->stream(function () use ($id) {
            $inicio = time();
            for ($intento = 0; $intento < 125 && ! connection_aborted(); $intento++) {
                try {
                    $respuesta = $this->motor()->timeout(5)->get(self::MOTOR.'/sesiones/'.$id);
                    $datos = $respuesta->json();
                    if ($respuesta->status() !== 200 || ! is_array($datos)
                        || ! in_array($datos['estado'] ?? null, ['preparando', 'listo', 'sin_video', 'error'], true)) {
                        echo "event: error\ndata: ".json_encode(['message' => 'No se pudo consultar el estado de reproducción.'])."\n\n";
                        @ob_flush();
                        flush();

                        return;
                    }
                    $progreso = [
                        'progress' => is_numeric($datos['progreso'] ?? null) ? (float) $datos['progreso'] : 0,
                        'downloaded' => is_numeric($datos['descargados'] ?? null) ? (int) $datos['descargados'] : 0,
                        'speed' => is_numeric($datos['velocidad'] ?? null) ? (int) $datos['velocidad'] : 0,
                        'peers' => is_numeric($datos['pares'] ?? null) ? (int) $datos['pares'] : 0,
                        'elapsed' => max(0, time() - $inicio),
                    ];
                    echo "event: progress\ndata: ".json_encode($progreso, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)."\n\n";
                    @ob_flush();
                    flush();

                    if ($datos['estado'] === 'listo') {
                        $videos = $datos['videos'] ?? [];
                        $video = is_array($videos) && array_is_list($videos) ? ($videos[0] ?? null) : null;
                        if (! is_array($video) || ! is_int($video['indice'] ?? null) || $video['indice'] < 0) {
                            echo "event: error\ndata: ".json_encode(['message' => 'No se encontró un vídeo válido en el torrent.'])."\n\n";
                        } else {
                            echo "event: ready\ndata: ".json_encode([
                                'url' => '/reproducciones/'.$id.'/video/'.$video['indice'],
                                'videos' => [$video], 'elapsed' => max(0, time() - $inicio),
                            ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)."\n\n";
                        }
                        @ob_flush();
                        flush();

                        return;
                    }
                    if (in_array($datos['estado'], ['error', 'sin_video'], true)) {
                        echo "event: error\ndata: ".json_encode(['message' => $datos['estado'] === 'error' ? 'No se pudo preparar el vídeo con los pares disponibles.' : 'No se encontró un vídeo compatible en el torrent.'])."\n\n";
                        @ob_flush();
                        flush();

                        return;
                    }
                } catch (Throwable) {
                    echo "event: error\ndata: ".json_encode(['message' => 'No se pudo consultar el estado de reproducción.'])."\n\n";
                    @ob_flush();
                    flush();

                    return;
                }
                sleep(1);
            }
            if (! connection_aborted()) {
                echo "event: error\ndata: ".json_encode(['message' => 'La búsqueda de pares superó el tiempo de espera.'])."\n\n";
                @ob_flush();
                flush();
            }
        }, 200, [
            'Content-Type' => 'text/event-stream; charset=utf-8',
            'Cache-Control' => 'no-cache, no-store',
            'X-Accel-Buffering' => 'no',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    public function video(Request $peticion, string $id, string $indice)
    {
        if (! $this->disponible()) {
            return $this->error(503, self::MENSAJE_NO_DISPONIBLE);
        }
        if (! $this->propia($peticion, $id)) {
            return $this->error(404);
        }
        if (! preg_match('/\A(?:0|[1-9][0-9]{0,3})\z/', $indice)) {
            return $this->error(404);
        }
        $rango = $peticion->header('Range');
        if ($rango !== null && (! is_string($rango) || strlen($rango) > 128 || ! preg_match('/\A[\x20-\x7e]+\z/', $rango))) {
            return $this->error(416);
        }
        try {
            $cliente = $this->motor()->timeout(180)->withOptions(['read_timeout' => 60]);
            if ($rango !== null) {
                $cliente = $cliente->withHeaders(['Range' => $rango]);
            }
            $url = self::MOTOR.'/sesiones/'.$id.'/video/'.$indice;
            $respuesta = $cliente->get($url);
            $codigo = $respuesta->status();
            if (! in_array($codigo, [200, 206, 404, 409, 416, 429, 503], true)) {
                return $this->error();
            }
            $cabeceras = ['Cache-Control' => 'no-store', 'X-Accel-Buffering' => 'no', 'X-Content-Type-Options' => 'nosniff'];
            foreach (['Content-Type', 'Content-Length', 'Content-Range', 'Accept-Ranges'] as $cabecera) {
                $valor = $respuesta->header($cabecera);
                if ($valor !== '') {
                    $cabeceras[$cabecera] = $valor;
                }
            }
            if (! in_array($codigo, [200, 206], true)) {
                unset($cabeceras['Content-Length'], $cabeceras['Content-Type']);

                return response()->noContent($codigo, $cabeceras);
            }
            $cuerpo = $respuesta->toPsrResponse()->getBody();

            if ($peticion->isMethod('HEAD')) {
                $cuerpo->close();

                return response('', $codigo, $cabeceras);
            }

            return $this->retransmitir($cuerpo, $codigo, $cabeceras);
        } catch (Throwable $error) {
            return $this->error();
        }
    }

    /**
     * Vídeo convertido al vuelo a MP4 con audio AAC (para fuentes con audio AC3/DTS que el navegador no reproduce).
     * No admite rangos: para saltar se pide de nuevo con «inicio» en segundos.
     */
    public function videoCompatible(Request $peticion, string $id, string $indice)
    {
        $comprobacion = $this->comprobarVideo($peticion, $id, $indice);
        if ($comprobacion !== null) {
            return $comprobacion;
        }
        $inicio = $this->segundos($peticion->query('inicio', '0'));
        if ($inicio === null) {
            return $this->error(422, 'El minuto de inicio no es válido.');
        }
        $audio = $peticion->query('audio', '0');
        if (! is_string($audio) || ! preg_match('/\A(?:0|[1-9][0-9]?)\z/', $audio) || (int) $audio > 31) {
            return $this->error(422, 'La pista de audio no es válida.');
        }
        $sub = $peticion->query('sub');
        if ($sub !== null && (! is_string($sub) || ! preg_match('/\A(?:0|[1-9][0-9]?)\z/', $sub) || (int) $sub > 63)) {
            return $this->error(422, 'El subtítulo no es válido.');
        }
        try {
            // Un salto deja la petición anterior abandonada: con 45 s sin datos el trabajador de PHP se libera solo (si no, unos
            // cuantos saltos con un torrent lento agotan todos los trabajadores y la web deja de responder).
            $respuesta = $this->motor()->timeout(0)->withOptions(['read_timeout' => 45])
                ->get(self::MOTOR.'/sesiones/'.$id.'/video/'.$indice.'/compatible?inicio='.$inicio.'&audio='.$audio.($sub === null ? '' : '&sub='.$sub));
            $codigo = $respuesta->status();
            if ($codigo === 503) {
                return $this->error(503, 'La conversión de audio no está disponible en el servicio de streaming.');
            }
            if (in_array($codigo, [404, 409, 429], true)) {
                return response()->noContent($codigo, ['Cache-Control' => 'no-store']);
            }
            if ($codigo !== 200 || $respuesta->header('Content-Type') !== 'video/mp4') {
                return $this->error();
            }

            return $this->retransmitir($respuesta->toPsrResponse()->getBody(), 200, [
                'Content-Type' => 'video/mp4', 'Cache-Control' => 'no-store', 'X-Accel-Buffering' => 'no', 'X-Content-Type-Options' => 'nosniff',
            ]);
        } catch (Throwable $error) {
            return $this->error();
        }
    }

    /** Segundo del archivo en el que aterrizará de verdad una conversión pedida en «inicio» (ver el motor). */
    public function inicioReal(Request $peticion, string $id, string $indice)
    {
        $comprobacion = $this->comprobarVideo($peticion, $id, $indice);
        if ($comprobacion !== null) {
            return $comprobacion;
        }
        $inicio = $this->segundos($peticion->query('inicio'));
        if ($inicio === null) {
            return $this->error(422, 'El minuto de inicio no es válido.');
        }
        try {
            $respuesta = $this->motor()->timeout(100)->withOptions(['stream' => false, 'read_timeout' => 100])->get(self::MOTOR.'/sesiones/'.$id.'/video/'.$indice.'/inicio-real?inicio='.$inicio);
            $valor = $respuesta->json('inicio');
            if (! $respuesta->successful() || ! is_numeric($valor) || $valor < 0 || $valor > 86400) {
                return $this->error($respuesta->status() === 503 ? 503 : 502);
            }

            $retardo = $respuesta->json('retardo');
            $retardo = is_numeric($retardo) && $retardo >= 0 && $retardo <= 1 ? (float) $retardo : 0.0;

            return response()->json(['inicio' => (float) $valor, 'retardo' => $retardo])->header('Cache-Control', 'no-store');
        } catch (Throwable $error) {
            return $this->error();
        }
    }

    /** Subtítulos del archivo: [{indice, idioma, titulo, codec, texto, forzado}]; solo los de «texto» se pueden mostrar. */
    public function subtitulos(Request $peticion, string $id, string $indice)
    {
        $comprobacion = $this->comprobarVideo($peticion, $id, $indice);
        if ($comprobacion !== null) {
            return $comprobacion;
        }
        try {
            $respuesta = $this->motor()->timeout(30)->withOptions(['stream' => false])->get(self::MOTOR.'/sesiones/'.$id.'/video/'.$indice.'/subtitulos');
            $lista = $respuesta->json('subtitulos');
            if ($respuesta->status() === 503) {
                return $this->error(503, 'La conversión no está disponible en el servicio de streaming.');
            }
            if (! $respuesta->successful() || ! is_array($lista) || ! array_is_list($lista) || count($lista) > 64) {
                return $this->error();
            }
            $pistas = [];
            foreach ($lista as $pista) {
                if (! is_array($pista) || ! is_int($pista['indice'] ?? null) || $pista['indice'] < 0 || $pista['indice'] > 63
                    || ! is_string($pista['idioma'] ?? null) || ! is_string($pista['titulo'] ?? null) || ! is_string($pista['codec'] ?? null)
                    || ! is_bool($pista['texto'] ?? null) || ! is_bool($pista['forzado'] ?? null)) {
                    return $this->error();
                }
                $pistas[] = ['indice' => $pista['indice'], 'idioma' => mb_substr($pista['idioma'], 0, 3), 'titulo' => mb_substr($pista['titulo'], 0, 80), 'codec' => mb_substr($pista['codec'], 0, 32), 'texto' => $pista['texto'], 'forzado' => $pista['forzado']];
            }

            return response()->json(['subtitulos' => $pistas])->header('Cache-Control', 'no-store');
        } catch (Throwable $error) {
            return $this->error();
        }
    }

    /** Una ventana de subtítulos en WebVTT con los tiempos originales del archivo. */
    public function subtitulo(Request $peticion, string $id, string $indice, string $pista)
    {
        $comprobacion = $this->comprobarVideo($peticion, $id, $indice);
        if ($comprobacion !== null) {
            return $comprobacion;
        }
        $desde = $this->segundos($peticion->query('desde'));
        if ($desde === null || ! preg_match('/\A(?:0|[1-9][0-9]?)\z/', $pista) || (int) $pista > 63) {
            return $this->error(422, 'La ventana de subtítulos no es válida.');
        }
        try {
            $respuesta = $this->motor()->timeout(70)->withOptions(['stream' => false])->get(self::MOTOR.'/sesiones/'.$id.'/video/'.$indice.'/subtitulo/'.$pista.'?desde='.$desde);
            $cuerpo = $respuesta->body();
            if ($respuesta->status() === 503) {
                return $this->error(503, 'Los subtítulos no están disponibles.');
            }
            if (! $respuesta->successful() || strlen($cuerpo) > 2097152 || ! str_starts_with($cuerpo, 'WEBVTT')) {
                return $this->error();
            }

            return response($cuerpo, 200, ['Content-Type' => 'text/vtt; charset=utf-8', 'Cache-Control' => 'no-store', 'X-Content-Type-Options' => 'nosniff']);
        } catch (Throwable $error) {
            return $this->error();
        }
    }

    /** Tira de miniaturas JPEG (12 fotogramas, uno cada 10 s) de una ventana de 2 minutos del vídeo. */
    public function miniaturas(Request $peticion, string $id, string $indice)
    {
        $comprobacion = $this->comprobarVideo($peticion, $id, $indice);
        if ($comprobacion !== null) {
            return $comprobacion;
        }
        $ventana = $peticion->query('ventana');
        if (! is_string($ventana) || ! preg_match('/\A(?:0|[1-9][0-9]{0,2})\z/', $ventana) || (int) $ventana > 719) {
            return $this->error(422, 'La ventana de miniaturas no es válida.');
        }
        try {
            $respuesta = $this->motor()->timeout(40)->withOptions(['stream' => false])->get(self::MOTOR.'/sesiones/'.$id.'/video/'.$indice.'/miniaturas?ventana='.$ventana);
            $cuerpo = $respuesta->body();
            if (in_array($respuesta->status(), [429, 503], true)) {
                return $this->error($respuesta->status(), 'Las miniaturas no están disponibles ahora.');
            }
            if (! $respuesta->successful() || strlen($cuerpo) > 524288 || ! str_starts_with($cuerpo, "\xFF\xD8\xFF")) {
                return $this->error();
            }

            return response($cuerpo, 200, ['Content-Type' => 'image/jpeg', 'Cache-Control' => 'private, max-age=3600', 'X-Content-Type-Options' => 'nosniff']);
        } catch (Throwable $error) {
            return $this->error();
        }
    }

    /** Segundos con hasta 3 decimales (0–86400) como texto, o null si no son válidos. */
    private function segundos(mixed $valor): ?string
    {
        if (! is_string($valor) || ! preg_match('/\A(?:0|[1-9][0-9]{0,5})(?:\.[0-9]{1,3})?\z/', $valor) || (float) $valor > 86400) {
            return null;
        }

        return $valor;
    }

    /** Pistas de audio del archivo: [{indice, idioma, titulo, codec, canales}] para que el usuario elija. */
    public function pistas(Request $peticion, string $id, string $indice)
    {
        $comprobacion = $this->comprobarVideo($peticion, $id, $indice);
        if ($comprobacion !== null) {
            return $comprobacion;
        }
        try {
            $respuesta = $this->motor()->timeout(30)->withOptions(['stream' => false])->get(self::MOTOR.'/sesiones/'.$id.'/video/'.$indice.'/pistas');
            $lista = $respuesta->json('pistas');
            if ($respuesta->status() === 503) {
                return $this->error(503, 'La conversión de audio no está disponible en el servicio de streaming.');
            }
            if (! $respuesta->successful() || ! is_array($lista) || ! array_is_list($lista) || count($lista) > 32) {
                return $this->error();
            }
            $pistas = [];
            foreach ($lista as $pista) {
                if (! is_array($pista) || ! is_int($pista['indice'] ?? null) || $pista['indice'] < 0 || $pista['indice'] > 31
                    || ! is_string($pista['idioma'] ?? null) || ! is_string($pista['titulo'] ?? null) || ! is_string($pista['codec'] ?? null)
                    || (($pista['canales'] ?? null) !== null && ! is_int($pista['canales']))) {
                    return $this->error();
                }
                $pistas[] = ['indice' => $pista['indice'], 'idioma' => mb_substr($pista['idioma'], 0, 3), 'titulo' => mb_substr($pista['titulo'], 0, 80), 'codec' => mb_substr($pista['codec'], 0, 16), 'canales' => $pista['canales'] ?? null];
            }

            return response()->json(['pistas' => $pistas])->header('Cache-Control', 'no-store');
        } catch (Throwable $error) {
            return $this->error();
        }
    }

    /** Duración en segundos del vídeo (o null si el motor no la sabe), para la barra del vídeo convertido. */
    public function duracion(Request $peticion, string $id, string $indice)
    {
        $comprobacion = $this->comprobarVideo($peticion, $id, $indice);
        if ($comprobacion !== null) {
            return $comprobacion;
        }
        try {
            $respuesta = $this->motor()->timeout(70)->withOptions(['stream' => false])->get(self::MOTOR.'/sesiones/'.$id.'/video/'.$indice.'/duracion');
            $valor = $respuesta->json('duracion');
            if (! $respuesta->successful() || ($valor !== null && (! is_numeric($valor) || $valor <= 0 || $valor > 86400 * 2))) {
                return $this->error();
            }

            return response()->json(['duracion' => $valor === null ? null : (float) $valor])->header('Cache-Control', 'no-store');
        } catch (Throwable $error) {
            return $this->error();
        }
    }

    private function comprobarVideo(Request $peticion, string $id, string $indice): ?JsonResponse
    {
        if (! $this->disponible()) {
            return $this->error(503, self::MENSAJE_NO_DISPONIBLE);
        }
        if (! $this->propia($peticion, $id) || ! preg_match('/\A(?:0|[1-9][0-9]{0,3})\z/', $indice)) {
            return $this->error(404);
        }

        return null;
    }

    /** Pasa el cuerpo del motor al navegador por trozos y lo corta si el navegador se va. */
    private function retransmitir(StreamInterface $cuerpo, int $codigo, array $cabeceras): StreamedResponse
    {
        return response()->stream(function () use ($cuerpo) {
            try {
                while (! $cuerpo->eof() && ! connection_aborted()) {
                    $trozo = $cuerpo->read(65536);
                    if ($trozo === '') {
                        break;
                    }
                    echo $trozo;
                    flush();
                }
            } catch (Throwable $error) {
                // La conexión se interrumpe sin revelar detalles del motor.
            } finally {
                $cuerpo->close();
            }
        }, $codigo, $cabeceras);
    }

    public function eliminar(Request $peticion, string $id)
    {
        if (! $this->disponible()) {
            return $this->error(503, self::MENSAJE_NO_DISPONIBLE);
        }
        if (! $this->propia($peticion, $id)) {
            return $this->error(404);
        }
        try {
            $respuesta = $this->motor()->delete(self::MOTOR.'/sesiones/'.$id);
            if (! in_array($respuesta->status(), [204, 404], true)) {
                return $this->error();
            }
            $peticion->session()->put('reproducciones', array_values(array_diff($peticion->session()->get('reproducciones', []), [$id])));
            $peticion->session()->forget('reproduccion_caduca');

            return response()->noContent($respuesta->status())->header('Cache-Control', 'no-store');
        } catch (Throwable $error) {
            return $this->error();
        }
    }
}
