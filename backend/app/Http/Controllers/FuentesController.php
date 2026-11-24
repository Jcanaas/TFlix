<?php

namespace App\Http\Controllers;

use App\Servicios\BuscadorTorrents;
use App\Servicios\Torrentio;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Throwable;

class FuentesController extends Controller
{
    public function __invoke(Request $peticion, Torrentio $torrentio, BuscadorTorrents $buscador): JsonResponse
    {
        if (! in_array(config('session.driver'), ['file', 'database', 'array'], true)) {
            return response()->json(['error' => 'Las fuentes y la reproducción no están disponibles ahora mismo por un problema de configuración del servidor. Avisa a quien administra TFlix.'], 503)->header('Cache-Control', 'no-store');
        }

        $datos = $peticion->query();
        $tipo = $datos['tipo'] ?? null;
        $maxEpisodio = $tipo === 'anime' ? 9999 : 999;
        $reglas = [
            'tipo' => ['required', 'in:pelicula,serie,anime'],
            'nombre' => ['required', 'string', 'max:200'],
            'temporada' => ['required_if:tipo,serie,anime', 'prohibited_if:tipo,pelicula', 'integer', 'between:0,999'],
            'episodio' => ['required_if:tipo,serie,anime', 'prohibited_if:tipo,pelicula', 'integer', "between:0,$maxEpisodio"],
        ];
        $reglas['id'] = $tipo === 'anime'
            ? ['required', 'regex:/\A[1-9][0-9]{0,11}\z/']
            : ['required', 'integer', 'between:1,2147483647'];
        $validacion = Validator::make($datos, $reglas);

        if ($validacion->fails() || array_diff(array_keys($datos), ['tipo', 'id', 'nombre', 'temporada', 'episodio'])
            || ! is_string($datos['nombre'] ?? null) || trim($datos['nombre']) === ''
            || preg_match('/[\x00-\x1f\x7f]/', $datos['nombre'])
            || ($tipo === 'pelicula' && (array_key_exists('temporada', $datos) || array_key_exists('episodio', $datos)))) {
            return response()->json(['error' => 'Los parámetros de consulta no son válidos.'], 422);
        }

        $referencias = array_filter($peticion->session()->get('fuentes_reproduccion', []), fn ($fuente) => is_array($fuente) && ($fuente['caduca'] ?? 0) > time());
        $peticion->session()->put('fuentes_reproduccion', $referencias);
        try {
            $resultado = $torrentio->buscar(
                $tipo === 'anime' ? 'serie' : $tipo,
                $tipo === 'anime' ? $datos['id'] : (int) $datos['id'],
                trim($datos['nombre']),
                isset($datos['temporada']) ? (int) $datos['temporada'] : null,
                isset($datos['episodio']) ? (int) $datos['episodio'] : null,
                $tipo === 'anime',
            );
        } catch (Throwable) {
            $resultado = ['estado' => 'no_disponible', 'resultados' => []];
        }

        $estado = $resultado['estado'] ?? null;
        if (! in_array($estado, ['ok', 'sin_id_imdb', 'sin_configurar', 'no_disponible', 'respuesta_invalida'], true)
            || ! is_array($resultado['resultados'] ?? null) || ! array_is_list($resultado['resultados']) || count($resultado['resultados']) > 500) {
            $estado = 'respuesta_invalida';
            $resultado['resultados'] = [];
        }

        try {
            $resultadosDirectos = $buscador->buscar(trim($datos['nombre']), $tipo, 15, $tipo !== 'anime');
            $estadoDirecto = 'ok';
        } catch (Throwable $error) {
            $resultadosDirectos = [];
            $estadoDirecto = str_contains($error->getMessage(), 'Node.js') ? 'node_requerido' : 'no_disponible';
        }

        $fuentes = [];
        $nuevas = [];
        $filas = array_merge($estado === 'ok' ? $resultado['resultados'] : [], $resultadosDirectos);
        $vistos = [];
        foreach ($filas as $fila) {
            if (! is_array($fila) || ! is_string($fila['info_hash'] ?? null)
                || ! preg_match('/\A[a-f0-9]{40}\z/', $fila['info_hash'])
                || (($fila['file_index'] ?? null) !== null && (! is_int($fila['file_index']) || $fila['file_index'] < 0 || $fila['file_index'] > 9999))
                || ! is_string($fila['nombre'] ?? null) || ! is_string($fila['proveedor'] ?? null)) {
                continue;
            }
            if (isset($vistos[$fila['info_hash']])) {
                continue;
            }
            $vistos[$fila['info_hash']] = true;

            $referencia = bin2hex(random_bytes(32));
            $referencias[$referencia] = [
                'info_hash' => $fila['info_hash'], 'file_index' => $fila['file_index'] ?? null,
                'episode' => isset($datos['episodio']) ? (int) $datos['episodio'] : null,
                'proveedor' => $fila['proveedor'], 'nombre' => $fila['nombre'], 'caduca' => time() + 1800,
            ];
            $nuevas[$referencia] = true;
            $fuentes[] = [
                'proveedor' => $fila['proveedor'], 'id' => (string) (count($fuentes) + 1),
                'nombre' => $fila['nombre'], 'idioma' => in_array($fila['idioma'] ?? null, ['castellano', 'latino', 'desconocido'], true) ? $fila['idioma'] : 'desconocido',
                'calidad' => in_array($fila['calidad'] ?? null, ['2160p', '1080p', '720p', '480p', 'desconocida'], true) ? $fila['calidad'] : 'desconocida',
                'tamano' => is_int($fila['tamano'] ?? null) && $fila['tamano'] >= 0 ? $fila['tamano'] : null,
                'semillas' => is_int($fila['semillas'] ?? null) && $fila['semillas'] >= 0 ? $fila['semillas'] : null,
                'pack' => ($fila['es_pack'] ?? false) === true,
                'castellano_seguro' => ($fila['castellano_seguro'] ?? false) === true,
                'afinidad' => $tipo === 'anime' ? $this->afinidad($fila['nombre'], trim($datos['nombre'])) : 0,
                'referencia' => $referencia,
            ];
        }

        // Orden: sin packs, con semillas, y entre las vivas: (anime) las que empiezan por el título buscado, luego el castellano
        // (seguro, probable), después el latino; dentro de cada grupo, más semillas y mejor calidad.
        $calidades = ['2160p' => 0, '1080p' => 1, '720p' => 2, '480p' => 3, 'desconocida' => 4];
        $rangoIdioma = fn (array $f) => $f['idioma'] === 'castellano' ? ($f['castellano_seguro'] ? 0 : 1) : ($f['idioma'] === 'latino' ? 2 : 3);
        usort($fuentes, function ($a, $b) use ($calidades, $rangoIdioma) {
            $semillasA = $a['semillas'] ?? 0;
            $semillasB = $b['semillas'] ?? 0;
            $claveA = [($a['pack'] ? 1 : 0), $semillasA >= 3 ? 0 : 1, $semillasA >= 3 ? $a['afinidad'] : 0, $semillasA >= 3 ? $rangoIdioma($a) : 4, -$semillasA, $calidades[$a['calidad']], $a['nombre'], $a['id']];
            $claveB = [($b['pack'] ? 1 : 0), $semillasB >= 3 ? 0 : 1, $semillasB >= 3 ? $b['afinidad'] : 0, $semillasB >= 3 ? $rangoIdioma($b) : 4, -$semillasB, $calidades[$b['calidad']], $b['nombre'], $b['id']];

            return $claveA <=> $claveB;
        });
        $fuentes = array_map(function ($f) {
            unset($f['castellano_seguro'], $f['afinidad']);

            return $f;
        }, $fuentes);
        $fuentes = array_slice($fuentes, 0, 15);
        // Solo se guardan las referencias de las fuentes que se devuelven (no las ~400 que puede traer Torrentio, que
        // desplazarían a las mejores del tope de 200 de la sesión).
        $devueltas = array_flip(array_column($fuentes, 'referencia'));
        $referencias = array_filter($referencias, fn ($clave) => ! isset($nuevas[$clave]) || isset($devueltas[$clave]), ARRAY_FILTER_USE_KEY);
        $peticion->session()->put('fuentes_reproduccion', array_slice($referencias, -200, null, true));

        return response()->json([
            'fuentes' => $fuentes,
            'proveedores' => [['nombre' => 'Torrentio', 'estado' => $estado], ['nombre' => 'Fuentes adicionales', 'estado' => $estadoDirecto]],
        ])->header('Cache-Control', 'no-store');
    }

    /**
     * Cuánto se parece el nombre de una fuente al título buscado (0 = mejor): 0 empieza por el título (tras quitar
     * etiquetas como [Grupo]), 1 lo contiene como palabras completas, 2 no. No descarta nada: un anime puede llamarse
     * distinto en los lanzamientos («Shingeki no Kyojin»), pero «Pocket Monsters» no debe ganar a «Monster».
     */
    private function afinidad(string $nombre, string $consulta): int
    {
        $palabras = function (string $texto): array {
            $limpio = \Normalizer::normalize($texto, \Normalizer::FORM_D);

            return preg_split('/[^a-z0-9]+/', strtolower(preg_replace('/\p{Mn}/u', '', (string) $limpio)), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        };
        $buscadas = array_values(array_filter($palabras($consulta), fn ($palabra) => strlen($palabra) >= 3));
        if ($buscadas === []) {
            return 0;
        }
        $propias = $palabras($nombre);
        if (array_diff($buscadas, $propias) !== []) {
            return 2;
        }
        $inicio = $palabras(preg_replace('/\A(?:\s*[\[(][^\])]*[\])])+/u', '', $nombre));

        if ($inicio !== [] && in_array($inicio[0], ['the', 'el', 'la', 'los', 'las', 'a', 'an'], true) && ! in_array($inicio[0], $palabras($consulta), true)) {
            array_shift($inicio);
        }
        $completas = $palabras($consulta);

        return array_slice($inicio, 0, count($completas)) === $completas ? 0 : 1;
    }
}
