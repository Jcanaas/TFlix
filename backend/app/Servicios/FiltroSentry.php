<?php

namespace App\Servicios;

use Sentry\Breadcrumb;
use Sentry\Event;
use Sentry\EventHint;
use Sentry\EventType;

/**
 * Limpia lo que TFlix envía a Sentry: nunca credenciales, claves de API, magnets, enlaces con parámetros ni datos de la persona
 * usuaria (correo, cookies, cuerpo de las peticiones, rutas de vídeo). Se conecta en config/sentry.php.
 */
class FiltroSentry
{
    public const OCULTO = '[filtrado]';

    private const CLAVE_SENSIBLE = '/key|token|secret|password|passwd|authorization|cookie|magnet|referencia|hash|csrf|session|email|correo/i';

    /** Evento de error: sin usuario, sin cuerpo ni cabeceras de la petición, con todos los textos limpios. */
    public static function evento(Event $evento, ?EventHint $pista = null): ?Event
    {
        if ($evento->getType() === EventType::transaction()) {
            return null;   // las trazas llevarían URLs y consultas: no se envían
        }
        $evento->setUser(null);
        $evento->setServerName(null);
        $peticion = $evento->getRequest();
        $evento->setRequest(array_filter([
            'method' => $peticion['method'] ?? null,
            'url' => isset($peticion['url']) ? self::limpiarUrl((string) $peticion['url']) : null,
        ]));
        if (($mensaje = $evento->getMessage()) !== null) {
            $evento->setMessage(self::limpiarTexto($mensaje));
        }
        foreach ($evento->getExceptions() as $excepcion) {
            $excepcion->setValue(self::limpiarTexto($excepcion->getValue()));
        }
        $evento->setExtra(self::limpiarMatriz($evento->getExtra()));
        $evento->setTags(self::limpiarMatriz($evento->getTags()));
        foreach ($evento->getContexts() as $nombre => $datos) {
            $evento->setContext($nombre, self::limpiarMatriz($datos));
        }
        $evento->setBreadcrumb(array_values(array_filter(array_map(self::migaDePan(...), $evento->getBreadcrumbs()))));

        return $evento;
    }

    /** Las transacciones (trazas de rendimiento) nunca se envían. */
    public static function descartar(mixed ...$argumentos): ?Event
    {
        return null;
    }

    /** Las migas de pan de peticiones HTTP y de base de datos se descartan: llevan URLs y consultas. */
    public static function migaDePan(Breadcrumb $miga): ?Breadcrumb
    {
        if (in_array($miga->getCategory(), ['http', 'sql.query', 'sql.transaction', 'redis'], true) || str_starts_with($miga->getCategory(), 'http.')) {
            return null;
        }
        $limpia = new Breadcrumb($miga->getLevel(), $miga->getType(), $miga->getCategory(), $miga->getMessage() === null ? null : self::limpiarTexto($miga->getMessage()), [], $miga->getTimestamp());
        foreach (self::limpiarMatriz($miga->getMetadata()) as $nombre => $valor) {
            $limpia = $limpia->withMetadata((string) $nombre, $valor);
        }

        return $limpia;
    }

    public static function limpiarUrl(string $url): string
    {
        return explode('#', explode('?', $url, 2)[0], 2)[0];
    }

    public static function limpiarTexto(string $texto): string
    {
        foreach (self::secretosConfigurados() as $secreto) {
            $texto = str_replace($secreto, self::OCULTO, $texto);
        }
        $texto = preg_replace('/magnet:\?[^\s"\'<>]*/i', 'magnet:'.self::OCULTO, $texto) ?? $texto;
        $texto = preg_replace('/(https?:\/\/[^\s?#"\'<>]+)\?[^\s"\'<>]*/i', '$1?'.self::OCULTO, $texto) ?? $texto;
        $texto = preg_replace('/\b(api[_-]?key|apikey|token|secret|password|passwd|authorization|access_token)=[^&\s"\']+/i', '$1='.self::OCULTO, $texto) ?? $texto;
        $texto = preg_replace('/\bBearer\s+[A-Za-z0-9._~+\/=-]+/i', 'Bearer '.self::OCULTO, $texto) ?? $texto;
        $texto = preg_replace('/\b[a-f0-9]{32,}\b/i', self::OCULTO, $texto) ?? $texto;
        $texto = preg_replace('/[A-Za-z0-9._%+-]+@[A-Za-z0-9.-]+\.[A-Za-z]{2,}/', self::OCULTO, $texto) ?? $texto;

        return $texto;
    }

    /**
     * @param  array<array-key, mixed>  $datos
     * @return array<array-key, mixed>
     */
    public static function limpiarMatriz(array $datos, int $profundidad = 0): array
    {
        $limpio = [];
        foreach ($datos as $clave => $valor) {
            if (is_string($clave) && preg_match(self::CLAVE_SENSIBLE, $clave)) {
                $limpio[$clave] = self::OCULTO;
            } elseif (is_array($valor)) {
                $limpio[$clave] = $profundidad < 5 ? self::limpiarMatriz($valor, $profundidad + 1) : self::OCULTO;
            } elseif (is_string($valor)) {
                $limpio[$clave] = self::limpiarTexto($valor);
            } else {
                $limpio[$clave] = is_scalar($valor) || $valor === null ? $valor : self::OCULTO;
            }
        }

        return $limpio;
    }

    /** @return list<string> */
    private static function secretosConfigurados(): array
    {
        $valores = [
            config('services.streaming.secret'), config('services.tmdb.key'), config('services.opensubtitles.key'),
            config('services.opensubtitles.password'), config('app.key'),
        ];

        return array_values(array_filter($valores, fn ($valor) => is_string($valor) && strlen($valor) >= 8));
    }
}
