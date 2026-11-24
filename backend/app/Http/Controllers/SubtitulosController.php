<?php

namespace App\Http\Controllers;

use App\Servicios\OpenSubtitles;
use App\Servicios\SubtitulosStremio;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;

class SubtitulosController extends Controller
{
    private const MENSAJES = [
        'sin_configurar' => 'Los subtítulos online no están configurados: falta la clave de OpenSubtitles.',
        'credenciales_invalidas' => 'OpenSubtitles rechazó la clave o la cuenta configuradas.',
        'no_disponible' => 'OpenSubtitles no está disponible ahora mismo. Inténtalo más tarde.',
    ];

    public function buscar(Request $peticion, OpenSubtitles $servicio, SubtitulosStremio $stremio): JsonResponse
    {
        $datos = $peticion->query();
        $validacion = Validator::make($datos, [
            'tipo' => ['required', 'in:pelicula,serie,anime'],
            'id' => ['required', 'regex:/\A[1-9][0-9]{0,11}\z/'],
            'nombre' => ['required', 'string', 'max:255'],
            'temporada' => ['sometimes', 'integer', 'between:0,200'],
            'episodio' => ['sometimes', 'integer', 'between:0,9999'],
            'release' => ['sometimes', 'string', 'max:300'],
            'anio' => ['sometimes', 'regex:/\A(?:19|20)[0-9]{2}\z/'],
        ]);
        if ($validacion->fails() || array_diff(array_keys($datos), ['tipo', 'id', 'nombre', 'temporada', 'episodio', 'release', 'anio'])
            || ($datos['tipo'] === 'pelicula' && (isset($datos['temporada']) || isset($datos['episodio'])))) {
            return response()->json(['error' => 'Los parámetros de búsqueda no son válidos.'], 422);
        }

        $consulta = [
            'tipo' => $datos['tipo'], 'id' => $datos['id'], 'nombre' => trim($datos['nombre']),
            'temporada' => isset($datos['temporada']) ? (int) $datos['temporada'] : null,
            'episodio' => isset($datos['episodio']) ? (int) $datos['episodio'] : null,
            'release' => $datos['release'] ?? '',
            'anio' => isset($datos['anio']) ? (int) $datos['anio'] : null,
        ];
        $os = $servicio->buscar($consulta);
        $st = $stremio->buscar($consulta);

        // Dos fuentes del mismo catálogo: OpenSubtitles (con clave: trae descargas y usuarios de confianza, pero gasta cuota) y los addons de
        // Stremio (sin clave ni cuota). Cuando las dos tienen el mismo lanzamiento se muestra con los datos de OpenSubtitles pero se descarga
        // por Stremio (mismo fichero, gratis). En anime el ID de Kitsu hace que Stremio acierte más que la búsqueda por nombre: va primero.
        $clave = fn (array $fila) => strtolower((string) preg_replace('/[^a-z0-9]+/i', '', (string) preg_replace('/\.(srt|ass|sub)\z/i', '', $fila['release']))).'|'.$fila['idioma'];
        $filasStremio = [];
        foreach ($st['estado'] === 'ok' ? $st['resultados'] : [] as $fila) {
            $filasStremio[$clave($fila)] ??= $fila;
        }
        $filasOs = [];
        foreach ($os['estado'] === 'ok' ? $os['resultados'] : [] as $fila) {
            $igual = $filasStremio[$clave($fila)] ?? null;
            if ($igual !== null) {
                unset($filasStremio[$clave($fila)]);
                $fila = ['id' => $igual['id'], 'seguro' => $igual['seguro']] + $fila;   // datos de OpenSubtitles, descarga por Stremio
                $fila['fuente'] = 'stremio';
            }
            $filasOs[] = $fila + ['fuente' => 'opensubtitles'];
        }
        $filasStremio = array_map(fn ($f) => $f + ['fuente' => 'stremio'], array_values($filasStremio));
        if ($datos['tipo'] === 'anime') {
            // Primero todo lo descargable por Stremio (los repetidos incluidos), bien ordenado; luego lo que solo tiene OpenSubtitles.
            $deStremio = array_merge($filasStremio, array_filter($filasOs, fn ($f) => $f['fuente'] === 'stremio'));
            usort($deStremio, fn ($x, $y) => [$x['idioma'] === 'latino' ? 1 : 0, $x['seguro'] ? 0 : 1, $y['afinidad'], $x['id']] <=> [$y['idioma'] === 'latino' ? 1 : 0, $y['seguro'] ? 0 : 1, $x['afinidad'], $y['id']]);
            $resultados = array_merge($deStremio, array_values(array_filter($filasOs, fn ($f) => $f['fuente'] !== 'stremio')));
        } else {
            $resultados = array_merge($filasOs, $filasStremio);
        }

        // Sin resultados: se avisa si alguna fuente FALLÓ (clave rechazada, servicio caído); «no configurada» o «título sin ID» no son un
        // fallo, simplemente no hay nada que ofrecer.
        if ($resultados === []) {
            $fallo = in_array($os['estado'], ['credenciales_invalidas', 'no_disponible'], true) ? $os['estado'] : ($st['estado'] === 'no_disponible' ? 'no_disponible' : null);
            if ($fallo !== null) {
                return $this->error($fallo);
            }
        }

        return response()->json(['subtitulos' => array_slice($resultados, 0, 10)])->header('Cache-Control', 'no-store');
    }

    public function descargar(string $id, OpenSubtitles $servicio, SubtitulosStremio $stremio)
    {
        $resultado = str_starts_with($id, 's') ? $stremio->descargar($id) : $servicio->descargar((int) $id);
        if ($resultado['estado'] !== 'ok') {
            return $this->error($resultado['estado'], $resultado['mensaje']);
        }

        return response($resultado['vtt'], 200, ['Content-Type' => 'text/vtt; charset=utf-8', 'Cache-Control' => 'no-store', 'X-Content-Type-Options' => 'nosniff']);
    }

    private function error(string $estado, ?string $mensaje = null): JsonResponse
    {
        $codigo = ['sin_configurar' => 503, 'credenciales_invalidas' => 503, 'cuota' => 429, 'caducado' => 404][$estado] ?? 502;

        return response()->json(['error' => $mensaje ?? self::MENSAJES[$estado] ?? self::MENSAJES['no_disponible'], 'estado' => $estado], $codigo)->header('Cache-Control', 'no-store');
    }
}
