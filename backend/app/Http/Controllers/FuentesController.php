<?php

namespace App\Http\Controllers;

use App\Servicios\LatTeam;
use App\Servicios\Torrenteros;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Throwable;

class FuentesController extends Controller
{
    public function __invoke(Request $peticion, LatTeam $latTeam, Torrenteros $torrenteros): JsonResponse
    {
        if (! in_array(config('session.driver'), ['file', 'database', 'array'], true)) {
            return response()->json(['error' => 'Las fuentes y la reproducción no están disponibles ahora mismo por un problema de configuración del servidor. Avisa a quien administra TFlix.'], 503)->header('Cache-Control', 'no-store');
        }
        $datos = $peticion->query();
        $validacion = Validator::make($datos, [
            'tipo' => ['required', 'in:pelicula,serie'],
            'id' => ['required', 'integer', 'between:1,2147483647'],
            'nombre' => ['required', 'string', 'max:200'],
            'temporada' => ['required_if:tipo,serie', 'prohibited_if:tipo,pelicula', 'integer', 'between:0,999'],
            'episodio' => ['required_if:tipo,serie', 'prohibited_if:tipo,pelicula', 'integer', 'between:0,999'],
        ]);
        if ($validacion->fails() || array_diff(array_keys($datos), ['tipo', 'id', 'nombre', 'temporada', 'episodio'])
            || ! is_string($datos['nombre'] ?? null) || trim($datos['nombre']) === ''
            || preg_match('/[\x00-\x1f\x7f]/', $datos['nombre'])
            || ($datos['tipo'] === 'pelicula' && (array_key_exists('temporada', $datos) || array_key_exists('episodio', $datos)))) {
            return response()->json(['error' => 'Los parámetros de consulta no son válidos.'], 422);
        }

        $referencias = array_filter($peticion->session()->get('fuentes_reproduccion', []), fn ($fuente) => is_array($fuente) && ($fuente['caduca'] ?? 0) > time());
        $peticion->session()->put('fuentes_reproduccion', $referencias);
        $fuentes = [];
        $estados = [];
        foreach (['lat-team' => $latTeam, 'torrenteros' => $torrenteros] as $nombre => $proveedor) {
            try {
                $respuesta = $proveedor->buscar(trim($datos['nombre']), (int) $datos['id'],
                    isset($datos['temporada']) ? (int) $datos['temporada'] : null,
                    isset($datos['episodio']) ? (int) $datos['episodio'] : null);
                $estado = $respuesta['estado'] ?? null;
                if (! in_array($estado, ['ok', 'sin_configurar', 'credenciales_invalidas', 'limite_excedido', 'no_disponible', 'respuesta_invalida'], true)
                    || ! is_array($respuesta['resultados'] ?? null) || ! array_is_list($respuesta['resultados']) || count($respuesta['resultados']) > 100) {
                    $estado = 'respuesta_invalida';
                }
                if ($estado === 'ok') {
                    foreach ($respuesta['resultados'] as $fila) {
                        $fuente = $this->normalizar($fila, $nombre);
                        if ($fuente !== null) {
                            $referencia = bin2hex(random_bytes(32));
                            $referencias = $peticion->session()->get('fuentes_reproduccion', []);
                            $referencias[$referencia] = ['proveedor' => $nombre, 'url' => $fila['enlace_descarga_privado'] ?? null, 'caduca' => time() + 1800];
                            $peticion->session()->put('fuentes_reproduccion', array_slice($referencias, -200, null, true));
                            $fuente['referencia'] = $referencia;
                            $fuentes[] = $fuente;
                        }
                    }
                }
            } catch (Throwable $error) {
                $estado = 'no_disponible';
            }
            $estados[] = ['nombre' => $nombre, 'estado' => $estado];
        }

        $calidades = ['2160p' => 0, '1080p' => 1, '720p' => 2, '480p' => 3, 'desconocida' => 4];
        usort($fuentes, fn ($a, $b) => [($a['idioma'] === 'castellano' ? 0 : 1), $calidades[$a['calidad']], $a['nombre'], $a['proveedor'], $a['id'], $a['tamano'] ?? -1, $a['semillas'] ?? -1]
            <=> [($b['idioma'] === 'castellano' ? 0 : 1), $calidades[$b['calidad']], $b['nombre'], $b['proveedor'], $b['id'], $b['tamano'] ?? -1, $b['semillas'] ?? -1]);

        return response()->json(['fuentes' => $fuentes, 'proveedores' => $estados])->header('Cache-Control', 'no-store');
    }

    private function normalizar(mixed $fila, string $proveedor): ?array
    {
        if (! is_array($fila) || ! (is_string($fila['id'] ?? null) || is_int($fila['id'] ?? null)) || ! is_string($fila['nombre'] ?? null) || trim($fila['nombre']) === ''
            || mb_strlen($fila['nombre']) > 500 || ! preg_match('/^[1-9][0-9]{0,18}$/D', (string) ($fila['id'] ?? ''))) {
            return null;
        }
        $nombre = $fila['nombre'];
        // Descartar nombres inseguros evita exponer credenciales, incluso las del otro proveedor.
        if (preg_match('~[\x00-\x1f\x7f]|https?://|magnet:|(?:passkey|token|api[_ -]?key|authorization)\s*[:=]~i', $nombre)) {
            return null;
        }
        foreach (['services.lat_team.token', 'services.torrenteros.token', 'services.tmdb.key', 'services.postmark.key', 'services.resend.key', 'services.ses.key', 'services.ses.secret', 'services.slack.notifications.bot_user_oauth_token'] as $clave) {
            $secreto = config($clave);
            if (is_string($secreto) && $secreto !== '' && str_contains($nombre, $secreto)) {
                return null;
            }
        }
        $enlace = $fila['enlace_descarga_privado'] ?? null;
        if (is_string($enlace)) {
            $partes = parse_url($enlace);
            foreach (array_merge(explode('/', $partes['path'] ?? ''), preg_split('/[&=]/', $partes['query'] ?? '')) as $parte) {
                $parte = rawurldecode($parte);
                if (strlen($parte) >= 8 && str_contains($nombre, $parte)) {
                    return null;
                }
            }
        }
        $patron = fn ($etiqueta) => preg_match('/(?<![\pL\pN])(?:'.$etiqueta.')(?![\pL\pN])/iu', $nombre) === 1;
        $vose = $patron('vose');
        $castellano = $patron('castellano|espa[nñ]ol[ ._-]*espa[nñ]a');
        $latino = $patron('latino(?:americano)?|espa[nñ]ol[ ._-]*latino');
        $idioma = $vose || ($castellano && $latino) ? 'desconocido' : ($castellano ? 'castellano' : ($latino ? 'latino' : 'desconocido'));
        $calidad = 'desconocida';
        foreach (['2160p', '1080p', '720p', '480p'] as $valor) {
            if ($patron($valor)) {
                $calidad = $valor;
                break;
            }
        }

        return ['proveedor' => $proveedor, 'id' => (string) $fila['id'], 'nombre' => $nombre,
            'idioma' => $idioma, 'calidad' => $calidad,
            'tamano' => is_int($fila['tamano'] ?? null) && $fila['tamano'] >= 0 ? $fila['tamano'] : null,
            'semillas' => is_int($fila['semillas'] ?? null) && $fila['semillas'] >= 0 ? $fila['semillas'] : null];
    }
}
