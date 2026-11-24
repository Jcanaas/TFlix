<?php

namespace App\Servicios;

use RuntimeException;

class BuscadorTorrents
{
    public function buscar(string $consulta, string $tipo, int $limite = 15, bool $espanol = false): array
    {
        $kind = match ($tipo) {
            'pelicula' => 'movie',
            'serie' => 'tv',
            'anime' => 'anime',
            default => throw new RuntimeException('El tipo de búsqueda no es válido.'),
        };
        $node = config('services.node.binary', 'node');
        $script = base_path('streaming/search.mjs');
        $directorio = base_path('streaming');
        if (! is_file($script) || ! is_string($node) || $node === '') {
            throw new RuntimeException('Falta Node.js o el buscador de torrents no está instalado. Instala Node.js desde nodejs.org.');
        }

        $comando = [$node, $script, 'search', $consulta, '--kind', $kind, '--limit', (string) min(15, max(1, $limite)), '--json'];
        if ($espanol && $tipo !== 'anime') {
            $comando[] = '--spanish';
        }
        $descriptores = [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
        $proceso = @proc_open($comando, $descriptores, $tubos, $directorio, null, ['bypass_shell' => true]);
        if (! is_resource($proceso)) {
            throw new RuntimeException('No se pudo iniciar Node.js. Instálalo desde nodejs.org.');
        }

        fclose($tubos[0]);
        stream_set_blocking($tubos[1], false);
        stream_set_blocking($tubos[2], false);
        $stdout = '';
        $stderr = '';
        $limiteTiempo = microtime(true) + 12;
        $codigo = null;
        try {
            do {
                $stdout .= stream_get_contents($tubos[1]);
                $stderr .= stream_get_contents($tubos[2]);
                if (strlen($stdout) > 2_000_000 || strlen($stderr) > 65_536) {
                    proc_terminate($proceso, 9);
                    throw new RuntimeException('El buscador devolvió una respuesta demasiado grande.');
                }
                $estado = proc_get_status($proceso);
                if (! $estado['running']) {
                    $codigo = $estado['exitcode'];
                    break;
                }
                if (microtime(true) >= $limiteTiempo) {
                    proc_terminate($proceso, 9);
                    throw new RuntimeException('La búsqueda de torrents tardó demasiado.');
                }
                usleep(50_000);
            } while (true);
            $stdout .= stream_get_contents($tubos[1]);
            $stderr .= stream_get_contents($tubos[2]);
        } finally {
            fclose($tubos[1]);
            fclose($tubos[2]);
            $codigoCierre = proc_close($proceso);
        }
        if ($codigo === -1) {
            $codigo = $codigoCierre;
        }
        if ($codigo !== 0) {
            if ($codigo === 127 || preg_match('/(?:node(?:\.exe)?.*(?:not found|no such file)|is not recognized)/i', $stderr)) {
                throw new RuntimeException('Falta Node.js para buscar torrents. Instálalo desde nodejs.org.');
            }
            throw new RuntimeException('La búsqueda de torrents no está disponible temporalmente.');
        }

        $resultados = json_decode($stdout, true);
        if (! is_array($resultados) || ! array_is_list($resultados)) {
            throw new RuntimeException('El buscador devolvió una respuesta no válida.');
        }

        $salida = [];
        foreach ($resultados as $resultado) {
            if (! is_array($resultado) || ! is_string($resultado['magnet'] ?? null)
                || ! preg_match('/\Amagnet:\?xt=urn:btih:([a-f0-9]{40})(?:&|$)/i', $resultado['magnet'], $coincidencia)) {
                continue;
            }
            $nombre = $resultado['name'] ?? null;
            $proveedor = $resultado['source'] ?? null;
            if (! is_string($nombre) || trim($nombre) === '' || mb_strlen($nombre) > 500
                || ! is_string($proveedor) || trim($proveedor) === '') {
                continue;
            }
            $idioma = ($resultado['spanish'] ?? false) === true
                ? (preg_match('/latino|latinoamericano|español\s*latino/i', $nombre) ? 'latino' : 'castellano')
                : 'desconocido';
            $salida[] = [
                'info_hash' => strtolower($coincidencia[1]), 'file_index' => null,
                'proveedor' => mb_substr($proveedor, 0, 80), 'nombre' => trim($nombre),
                'es_pack' => preg_match('/s0?\d+\s*[-–~]\s*s?0?\d+|seasons?\s+\d+\s*[-–~]\s*\d+|all\s*seasons|complete\s+(collection|series)/i', $nombre) === 1,
                'idioma' => $idioma,
                'calidad' => preg_match('/(?<![\pL\pN])2160p(?![\pL\pN])/iu', $nombre) ? '2160p'
                    : (preg_match('/(?<![\pL\pN])1080p(?![\pL\pN])/iu', $nombre) ? '1080p'
                        : (preg_match('/(?<![\pL\pN])720p(?![\pL\pN])/iu', $nombre) ? '720p'
                            : (preg_match('/(?<![\pL\pN])480p(?![\pL\pN])/iu', $nombre) ? '480p' : 'desconocida'))),
                'tamano' => $this->parseSize($resultado['size'] ?? null),
                'semillas' => is_int($resultado['seeders'] ?? null) && $resultado['seeders'] >= 0 ? $resultado['seeders'] : 0,
            ];
        }

        return $salida;
    }

    private function parseSize(mixed $valor): ?int
    {
        if (! is_string($valor) || ! preg_match('/\A([0-9]+(?:\.[0-9]+)?)\s*(B|KB|MB|GB|TB|KiB|MiB|GiB|TiB)\z/i', trim($valor), $coincidencia)) {
            return null;
        }
        $unidad = strtoupper($coincidencia[2]);
        $potencia = ['B' => 0, 'KB' => 1, 'MB' => 2, 'GB' => 3, 'TB' => 4, 'KIB' => 1, 'MIB' => 2, 'GIB' => 3, 'TIB' => 4][$unidad];
        $base = str_ends_with($unidad, 'IB') ? 1024 : 1000;
        $bytes = (float) $coincidencia[1] * ($base ** $potencia);

        return is_finite($bytes) && $bytes <= PHP_INT_MAX ? (int) round($bytes) : null;
    }
}
