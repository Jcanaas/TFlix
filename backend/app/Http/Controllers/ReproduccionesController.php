<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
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
        $dominio = match ($fuente['proveedor'] ?? null) {
            'lat-team' => 'lat-team.com', 'torrenteros' => 'torrenteros.org', default => null
        };
        $url = $fuente['url'] ?? null;
        $partes = is_string($url) && strlen($url) <= 4096 && filter_var($url, FILTER_VALIDATE_URL) ? parse_url($url) : false;
        if (! $dominio || ! is_array($partes) || ($partes['scheme'] ?? '') !== 'https' || ($partes['host'] ?? '') !== $dominio || isset($partes['user']) || isset($partes['pass']) || isset($partes['port']) || isset($partes['fragment'])) {
            return $this->error(404, 'Esta fuente ya no está disponible; busca las fuentes de nuevo y elige otra.');
        }
        try {
            $respuesta = Http::withoutRedirecting()->connectTimeout(5)->timeout(15)->withOptions(['stream' => true, 'proxy' => ''])->get($url);
            if ($respuesta->status() !== 200) {
                return $this->error();
            }
            $cuerpo = $respuesta->toPsrResponse()->getBody();
            $torrent = '';
            while (! $cuerpo->eof()) {
                $trozo = $cuerpo->read(min(8192, 1048577 - strlen($torrent)));
                if ($trozo === '' && ! $cuerpo->eof()) {
                    return $this->error();
                }
                $torrent .= $trozo;
                if (strlen($torrent) > 1048576) {
                    return $this->error(413, 'Este torrent es demasiado grande para reproducirlo.');
                }
            }
            if ($torrent === '') {
                return $this->error();
            }
            $respuesta = $this->motor()->withBody($torrent, 'application/x-bittorrent')->post(self::MOTOR.'/sesiones');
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
                if (! is_array($video) || ! is_int($video['indice'] ?? null) || $video['indice'] < 0 || ! is_int($video['tamano'] ?? null) || $video['tamano'] < 0 || ! in_array($video['tipo'] ?? null, ['video/mp4', 'video/webm', 'video/x-matroska'], true)) {
                    return $this->error();
                }
                $salida['videos'][] = array_intersect_key($video, array_flip(['indice', 'tamano', 'tipo']));
            }

            return response()->json($salida)->header('Cache-Control', 'no-store');
        } catch (Throwable $error) {
            return $this->error();
        }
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
            $cliente = $this->motor()->timeout(180)->withOptions(['read_timeout' => 180]);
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

            return response()->stream(function () use ($cuerpo, $peticion) {
                try {
                    if (! $peticion->isMethod('HEAD')) {
                        while (! $cuerpo->eof() && ! connection_aborted()) {
                            $trozo = $cuerpo->read(65536);
                            if ($trozo === '') {
                                break;
                            }
                            echo $trozo;
                            flush();
                        }
                    }
                } catch (Throwable $error) {
                    // La conexión se interrumpe sin revelar detalles del motor.
                } finally {
                    $cuerpo->close();
                }
            }, $codigo, $cabeceras);
        } catch (Throwable $error) {
            return $this->error();
        }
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
