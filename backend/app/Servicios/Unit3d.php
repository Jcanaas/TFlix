<?php

namespace App\Servicios;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use InvalidArgumentException;

abstract class Unit3d
{
    protected const DOMINIO = '';

    protected const CONFIGURACION = '';

    protected const PROVEEDOR = '';

    /**
     * Devuelve resultados para uso exclusivo del backend. El enlace puede contener una passkey.
     *
     * @return array{estado: string, resultados: array}
     */
    public function buscar(string $nombre, ?int $tmdbId = null, ?int $temporada = null, ?int $episodio = null, int $pagina = 1): array
    {
        $nombre = trim($nombre);
        if ($nombre === '' || mb_strlen($nombre) > 200 || preg_match('/[\x00-\x1f\x7f]/', $nombre)
            || ($tmdbId !== null && $tmdbId < 1)
            || ($temporada !== null && ($temporada < 0 || $temporada > 999))
            || ($episodio !== null && ($episodio < 0 || $episodio > 999 || $temporada === null))
            || $pagina < 1 || $pagina > 10) {
            throw new InvalidArgumentException('Parámetros de búsqueda inválidos.');
        }

        $token = config(static::CONFIGURACION);
        if (! is_string($token) || trim($token) === '') {
            return ['estado' => 'sin_configurar', 'resultados' => []];
        }

        $parametros = array_filter([
            'name' => $nombre, 'tmdbId' => $tmdbId, 'seasonNumber' => $temporada,
            'episodeNumber' => $episodio, 'page' => $pagina, 'perPage' => 100,
        ], fn ($valor) => $valor !== null);

        try {
            $respuesta = Http::acceptJson()->withToken($token)->connectTimeout(5)->timeout(10)
                ->withoutRedirecting()->get('https://'.static::DOMINIO.'/api/torrents/filter', $parametros);
        } catch (ConnectionException $excepcion) {
            return ['estado' => 'no_disponible', 'resultados' => []];
        }

        if (! $respuesta->successful()) {
            return ['estado' => match ($respuesta->status()) {
                401, 403 => 'credenciales_invalidas',
                429 => 'limite_excedido',
                default => 'no_disponible',
            }, 'resultados' => []];
        }

        $datos = $respuesta->json();
        if (! is_array($datos) || ! isset($datos['data']) || ! is_array($datos['data']) || ! array_is_list($datos['data']) || count($datos['data']) > 100) {
            return ['estado' => 'respuesta_invalida', 'resultados' => []];
        }

        $resultados = [];
        foreach ($datos['data'] as $fila) {
            $atributos = is_array($fila) ? ($fila['attributes'] ?? null) : null;
            $id = is_array($fila) ? ($fila['id'] ?? null) : null;
            if (! is_array($atributos) || ! (is_int($id) || is_string($id)) || ! preg_match('/^[1-9][0-9]{0,18}$/D', (string) $id)
                || ! is_string($atributos['name'] ?? null) || trim($atributos['name']) === ''
                || mb_strlen($atributos['name']) > 500 || str_contains($atributos['name'], $token)
                || ! $this->urlValida($atributos['download_link'] ?? null)) {
                return ['estado' => 'respuesta_invalida', 'resultados' => []];
            }

            $resultados[] = [
                'proveedor' => static::PROVEEDOR, 'id' => (string) $id, 'nombre' => $atributos['name'],
                'idioma' => 'desconocido',
                'tamano' => $this->numeroNoNegativo($atributos['size'] ?? null),
                'semillas' => $this->numeroNoNegativo($atributos['seeders'] ?? null),
                'pares' => $this->numeroNoNegativo($atributos['leechers'] ?? null),
                'enlace_descarga_privado' => $atributos['download_link'],
            ];
        }

        return ['estado' => 'ok', 'resultados' => $resultados];
    }

    private function numeroNoNegativo(mixed $valor): ?int
    {
        return is_int($valor) && $valor >= 0 ? $valor : null;
    }

    private function urlValida(mixed $url): bool
    {
        if (! is_string($url) || strlen($url) > 4096 || ! filter_var($url, FILTER_VALIDATE_URL)) {
            return false;
        }
        $partes = parse_url($url);

        return is_array($partes) && ($partes['scheme'] ?? '') === 'https'
            && ($partes['host'] ?? '') === static::DOMINIO
            && ! isset($partes['user']) && ! isset($partes['pass']) && ! isset($partes['port'])
            && ! isset($partes['fragment']);
    }
}
