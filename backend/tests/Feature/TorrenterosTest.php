<?php

namespace Tests\Feature;

use App\Servicios\LatTeam;
use App\Servicios\Torrenteros;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class TorrenterosTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['services.torrenteros.token' => 'token-ttr', 'services.lat_team.token' => 'token-lat']);
        Http::preventStrayRequests();
    }

    public function test_busca_y_normaliza_sin_descargar(): void
    {
        Http::fake(['torrenteros.org/*' => Http::response(['data' => [[
            'id' => 123, 'attributes' => [
                'name' => 'Película 1080p', 'size' => 1234, 'seeders' => 12, 'leechers' => 3,
                'download_link' => 'https://torrenteros.org/api/torrents/123/download/passkey',
                'description' => 'token-ttr',
            ],
        ]]])]);

        $resultado = app(Torrenteros::class)->buscar(' Película ', 42, 0, 1, 2);
        $this->assertSame(['estado' => 'ok', 'resultados' => [[
            'proveedor' => 'torrenteros', 'id' => '123', 'nombre' => 'Película 1080p',
            'idioma' => 'desconocido', 'tamano' => 1234, 'semillas' => 12, 'pares' => 3,
            'enlace_descarga_privado' => 'https://torrenteros.org/api/torrents/123/download/passkey',
        ]]], $resultado);
        $this->assertStringNotContainsString('token-ttr', json_encode($resultado));
        Http::assertSent(fn (Request $peticion) => $peticion->method() === 'GET'
            && str_starts_with($peticion->url(), 'https://torrenteros.org/api/torrents/filter?')
            && $peticion->hasHeader('Authorization', 'Bearer token-ttr')
            && ! str_contains($peticion->url(), 'token-ttr')
            && $peticion['name'] === 'Película' && $peticion['tmdbId'] === 42
            && $peticion['seasonNumber'] === 0 && $peticion['episodeNumber'] === 1
            && $peticion['page'] === 2 && $peticion['perPage'] === 100);
        Http::assertSentCount(1);
    }

    public function test_credenciales_aisladas_en_ambos_sentidos(): void
    {
        Http::fake(['*' => Http::response(['data' => []])]);
        app(Torrenteros::class)->buscar('Título');
        app(LatTeam::class)->buscar('Título');
        Http::assertSent(fn (Request $r) => str_starts_with($r->url(), 'https://torrenteros.org/') && $r->hasHeader('Authorization', 'Bearer token-ttr'));
        Http::assertSent(fn (Request $r) => str_starts_with($r->url(), 'https://lat-team.com/') && $r->hasHeader('Authorization', 'Bearer token-lat'));
        Http::assertSentCount(2);
    }

    public function test_busca_episodio_cero(): void
    {
        Http::fake(['torrenteros.org/*' => Http::response(['data' => []])]);
        $this->assertSame(['estado' => 'ok', 'resultados' => []], app(Torrenteros::class)->buscar('Serie', 42, 0, 0));
        Http::assertSent(fn (Request $peticion) => str_starts_with($peticion->url(), 'https://torrenteros.org/')
            && $peticion['seasonNumber'] === 0 && $peticion['episodeNumber'] === 0);
        Http::assertSentCount(1);
    }

    #[DataProvider('tokensAusentes')]
    public function test_sin_token_propio_no_usa_el_de_lat_team(?string $token): void
    {
        config(['services.torrenteros.token' => $token]);
        Http::fake();
        $this->assertSame(['estado' => 'sin_configurar', 'resultados' => []], app(Torrenteros::class)->buscar('Título'));
        Http::assertNothingSent();
    }

    public static function tokensAusentes(): array
    {
        return [[null], [''], ['  ']];
    }

    #[DataProvider('parametrosInvalidos')]
    public function test_parametros_invalidos_no_envian_peticion(array $parametros): void
    {
        Http::fake();
        try {
            app(Torrenteros::class)->buscar(...$parametros);
            $this->fail('Se esperaba una excepción.');
        } catch (InvalidArgumentException $error) {
            $this->assertSame('Parámetros de búsqueda inválidos.', $error->getMessage());
            Http::assertNothingSent();
        }
    }

    public static function parametrosInvalidos(): array
    {
        return [[[' ']], [[str_repeat('a', 201)]], [["a\nb"]], [['a', 0]], [['a', null, -1]], [['a', null, 1000]], [['a', null, null, 1]], [['a', null, null, 0]], [['a', null, 1, -1]], [['a', null, 1, 1000]], [['a', null, null, null, 0]], [['a', null, null, null, 11]]];
    }

    #[DataProvider('erroresHttp')]
    public function test_fallos_y_redireccion_no_filtran_datos(int $codigo, string $estado): void
    {
        Http::fake(['*' => Http::response('token-ttr passkey', $codigo, ['Location' => 'https://evil.test/'])]);
        $this->assertSame(['estado' => $estado, 'resultados' => []], app(Torrenteros::class)->buscar('Título'));
        Http::assertSentCount(1);
    }

    public static function erroresHttp(): array
    {
        return [[401, 'credenciales_invalidas'], [403, 'credenciales_invalidas'], [429, 'limite_excedido'], [500, 'no_disponible'], [302, 'no_disponible']];
    }

    public function test_error_de_conexion(): void
    {
        Http::fake(['*' => Http::failedConnection('token-ttr passkey')]);
        $this->assertSame(['estado' => 'no_disponible', 'resultados' => []], app(Torrenteros::class)->buscar('Título'));
    }

    public function test_lista_vacia_y_campos_opcionales_invalidos(): void
    {
        Http::fakeSequence()->push(['data' => []])->push(['data' => [[
            'id' => '1', 'attributes' => ['name' => 'Título', 'download_link' => 'https://torrenteros.org/a', 'size' => -1, 'seeders' => '10'],
        ]]]);
        $this->assertSame(['estado' => 'ok', 'resultados' => []], app(Torrenteros::class)->buscar('Título'));
        $resultado = app(Torrenteros::class)->buscar('Título');
        $this->assertSame([null, null, null], array_values(array_intersect_key($resultado['resultados'][0], array_flip(['tamano', 'semillas', 'pares']))));
        Http::assertSent(fn (Request $r) => $r['page'] === 1 && ! isset($r['tmdbId']));
    }

    #[DataProvider('respuestasInvalidas')]
    public function test_rechaza_respuestas_y_urls_invalidas(mixed $datos): void
    {
        Http::fake(['*' => Http::response($datos)]);
        $this->assertSame(['estado' => 'respuesta_invalida', 'resultados' => []], app(Torrenteros::class)->buscar('Título'));
    }

    public static function respuestasInvalidas(): array
    {
        $fila = fn ($id, $nombre, $url) => ['data' => [['id' => $id, 'attributes' => ['name' => $nombre, 'download_link' => $url]]]];

        return [
            ['no json'], [['data' => 'incorrecto']], [['data' => ['a' => 1]]], [['data' => array_fill(0, 101, [])]],
            [$fila('0', 'Título', 'https://torrenteros.org/a')], [$fila('../1', 'Título', 'https://torrenteros.org/a')],
            [$fila('1', ' ', 'https://torrenteros.org/a')], [$fila('1', 'token-ttr', 'https://torrenteros.org/a')],
            [$fila('1', 'Título', 'http://torrenteros.org/a')], [$fila('1', 'Título', 'https://torrenteros.org.evil.test/a')],
            [$fila('1', 'Título', 'https://sub.torrenteros.org/a')], [$fila('1', 'Título', 'https://lat-team.com/a')],
            [$fila('1', 'Título', 'https://torrenteros.org@evil.test/a')], [$fila('1', 'Título', 'https://user@torrenteros.org/a')],
            [$fila('1', 'Título', 'https://torrenteros.org:443/a')], [$fila('1', 'Título', 'https://torrenteros.org/a#fragmento')],
            [$fila('1', 'Título', null)], [$fila('1', 'Título', 'https://torrenteros.org/'.str_repeat('a', 4096))],
        ];
    }
}
