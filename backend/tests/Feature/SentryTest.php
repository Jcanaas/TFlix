<?php

namespace Tests\Feature;

use App\Servicios\FiltroSentry;
use ReflectionProperty;
use RuntimeException;
use Sentry\Breadcrumb;
use Sentry\ClientBuilder;
use Sentry\Event;
use Sentry\State\Hub;
use Sentry\State\HubInterface;
use Sentry\Transport\Result;
use Sentry\Transport\ResultStatus;
use Sentry\Transport\TransportInterface;
use Tests\TestCase;

class SentryTest extends TestCase
{
    private const DSN = 'https://clave@o1.ingest.sentry.io/1';

    private function transporteEspia(): object
    {
        return new class implements TransportInterface
        {
            /** @var list<Event> */
            public array $eventos = [];

            public function send(Event $event): Result
            {
                $this->eventos[] = $event;

                return new Result(ResultStatus::success(), $event);
            }

            public function close(?int $timeout = null): Result
            {
                return new Result(ResultStatus::success());
            }
        };
    }

    /** Cliente con la misma configuración de privacidad que la app pero con un DSN falso y un transporte que solo guarda. */
    private function hubConEspia(object $espia): HubInterface
    {
        $cliente = ClientBuilder::create([
            'dsn' => self::DSN,
            'send_default_pii' => config('sentry.send_default_pii'),
            'before_send' => config('sentry.before_send'),
            'before_send_transaction' => config('sentry.before_send_transaction'),
            'before_breadcrumb' => config('sentry.before_breadcrumb'),
        ])->setTransport($espia)->getClient();

        return new Hub($cliente);
    }

    public function test_sin_dsn_no_se_envia_nada(): void
    {
        $this->assertNull(config('sentry.dsn'));
        $cliente = $this->app->make(HubInterface::class)->getClient();
        $this->assertNull($cliente?->getOptions()->getDsn());
        $transporte = new ReflectionProperty($cliente, 'transport');
        $resultado = $transporte->getValue($cliente)->send(Event::createEvent());
        $this->assertSame((string) ResultStatus::skipped(), (string) $resultado->getStatus(), 'sin DSN el transporte omite el envío');
    }

    public function test_la_privacidad_esta_configurada_de_serie(): void
    {
        $this->assertFalse(config('sentry.send_default_pii'));
        $this->assertNull(config('sentry.traces_sample_rate'));
        $this->assertFalse(config('sentry.enable_logs'));
        foreach (config('sentry.breadcrumbs') as $nombre => $activo) {
            $this->assertFalse($activo, "breadcrumbs.$nombre");
        }
        $this->assertSame([FiltroSentry::class, 'evento'], config('sentry.before_send'));
    }

    public function test_un_error_enviado_no_lleva_credenciales_magnets_ni_datos_personales(): void
    {
        config(['services.tmdb.key' => 'clave-tmdb-123456', 'services.streaming.secret' => str_repeat('ab', 32)]);
        $espia = $this->transporteEspia();
        $hub = $this->hubConEspia($espia);
        $hub->configureScope(function ($ambito): void {
            $ambito->setUser(['id' => 7, 'email' => 'ana@example.com', 'ip_address' => '10.0.0.5']);
            $ambito->setExtra('referencia', 'magnet:?xt=urn:btih:'.str_repeat('a', 40));
            $ambito->setExtra('nota', 'usa api_key=ABCDEF y la clave-tmdb-123456');
            $ambito->setTag('authorization', 'Bearer abc.def.ghi');
            $ambito->setTag('seccion', 'reproduccion');
        });
        $hub->addBreadcrumb(new Breadcrumb(Breadcrumb::LEVEL_INFO, Breadcrumb::TYPE_DEFAULT, 'http', 'GET https://api.themoviedb.org/3/movie/1?api_key=SECRETO'));
        $hub->addBreadcrumb(new Breadcrumb(Breadcrumb::LEVEL_INFO, Breadcrumb::TYPE_DEFAULT, 'app', 'Fuente https://torrentio.strem.fun/x?magnet=1 elegida', ['correo' => 'a@b.com', 'ok' => 'bien']));

        $hub->captureException(new RuntimeException('Fallo con https://api.themoviedb.org/3/x?api_key=SECRETO, magnet:?xt=urn:btih:'.str_repeat('b', 40).' y '.str_repeat('ab', 32).' por ana@example.com'));

        $this->assertCount(1, $espia->eventos);
        $evento = $espia->eventos[0];
        $carga = json_encode([
            $evento->getExceptions()[0]->getValue(), $evento->getExtra(), $evento->getTags(), $evento->getRequest(),
            array_map(fn (Breadcrumb $m) => [$m->getCategory(), $m->getMessage(), $m->getMetadata()], $evento->getBreadcrumbs()),
        ], JSON_UNESCAPED_SLASHES);
        foreach (['SECRETO', 'ABCDEF', 'clave-tmdb-123456', 'ana@example.com', 'a@b.com', 'btih', 'abc.def.ghi', str_repeat('ab', 32), 'api.themoviedb.org/3/movie', 'magnet=1'] as $prohibido) {
            $this->assertStringNotContainsString($prohibido, $carga, "no debe aparecer: $prohibido");
        }
        $this->assertNull($evento->getUser());
        $this->assertSame('reproduccion', $evento->getTags()['seccion']);
        $this->assertSame('Fallo con https://api.themoviedb.org/3/x?[filtrado] magnet:[filtrado] y [filtrado] por [filtrado]', $evento->getExceptions()[0]->getValue());
        $categorias = array_map(fn (Breadcrumb $m) => $m->getCategory(), $evento->getBreadcrumbs());
        $this->assertSame(['app'], $categorias, 'las migas de peticiones HTTP se descartan');
        $this->assertSame('bien', $evento->getBreadcrumbs()[0]->getMetadata()['ok']);
    }

    public function test_la_peticion_solo_conserva_metodo_y_ruta(): void
    {
        $evento = Event::createEvent();
        $evento->setRequest([
            'method' => 'POST', 'url' => 'https://tflix.test/reproducciones?magnet=magnet:?xt=urn:btih:x#a',
            'query_string' => 'magnet=1', 'cookies' => ['sesion' => 'x'], 'headers' => ['Authorization' => 'Bearer x'], 'data' => ['password' => 'x'],
        ]);
        $evento->setUser(null);

        $limpio = FiltroSentry::evento($evento);

        $this->assertSame(['method' => 'POST', 'url' => 'https://tflix.test/reproducciones'], $limpio->getRequest());
    }

    public function test_las_trazas_de_rendimiento_nunca_se_envian(): void
    {
        $this->assertNull(FiltroSentry::evento(Event::createTransaction()));
        $this->assertNull(FiltroSentry::descartar(Event::createTransaction()));
        $this->assertNull(config('sentry.traces_sample_rate'));
    }

    public function test_limpiar_texto_cubre_los_casos_habituales(): void
    {
        $casos = [
            'sin nada' => 'sin nada',
            'https://x.test/ruta' => 'https://x.test/ruta',
            'https://x.test/a?b=1&c=2' => 'https://x.test/a?[filtrado]',
            'token=abc password=xyz' => 'token=[filtrado] password=[filtrado]',
            'Authorization: Bearer abc.def' => 'Authorization: Bearer [filtrado]',
            'magnet:?xt=urn:btih:abc&dn=Peli' => 'magnet:[filtrado]',
            'hash '.str_repeat('f', 40).' fin' => 'hash [filtrado] fin',
            'escribe a ana.lopez+x@correo.example.es ya' => 'escribe a [filtrado] ya',
        ];
        foreach ($casos as $entrada => $esperado) {
            $this->assertSame($esperado, FiltroSentry::limpiarTexto($entrada), $entrada);
        }
        $this->assertSame(
            ['a' => ['password' => '[filtrado]', 'ok' => 1], 'referencia' => '[filtrado]', 'objeto' => '[filtrado]'],
            FiltroSentry::limpiarMatriz(['a' => ['password' => 'x', 'ok' => 1], 'referencia' => 'x', 'objeto' => new \stdClass]),
        );
    }
}
