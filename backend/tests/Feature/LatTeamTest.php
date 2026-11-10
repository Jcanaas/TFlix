<?php

namespace Tests\Feature;

use App\Servicios\LatTeam;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class LatTeamTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['services.lat_team.token' => 'token-privado']);
        Http::preventStrayRequests();
    }

    public function test_busca_y_normaliza_sin_descargar(): void
    {
        Http::fake(['lat-team.com/*' => Http::response(['data' => [[
            'id' => '123', 'attributes' => [
                'name' => 'Una película 1080p', 'size' => 1234, 'seeders' => 12, 'leechers' => 3,
                'download_link' => 'https://lat-team.com/api/torrents/123/download/passkey-privada',
                'description' => 'tracker y token-privado',
            ],
        ]]])]);

        $resultado = app(LatTeam::class)->buscar('Película', 42, 0, 1, 2);
        $this->assertSame(['estado' => 'ok', 'resultados' => [[
            'proveedor' => 'lat-team', 'id' => '123', 'nombre' => 'Una película 1080p',
            'idioma' => 'desconocido', 'tamano' => 1234, 'semillas' => 12, 'pares' => 3,
            'enlace_descarga_privado' => 'https://lat-team.com/api/torrents/123/download/passkey-privada',
        ]]], $resultado);
        $this->assertStringNotContainsString('token-privado', json_encode($resultado));
        Http::assertSent(fn (Request $peticion) => $peticion->method() === 'GET'
            && str_starts_with($peticion->url(), 'https://lat-team.com/api/torrents/filter?')
            && $peticion->hasHeader('Authorization', 'Bearer token-privado')
            && ! str_contains($peticion->url(), 'token-privado')
            && $peticion['name'] === 'Película' && $peticion['tmdbId'] === 42
            && $peticion['seasonNumber'] === 0 && $peticion['episodeNumber'] === 1
            && $peticion['page'] === 2 && $peticion['perPage'] === 100);
        Http::assertSentCount(1);
    }

    public function test_lista_vacia_y_campos_opcionales(): void
    {
        Http::fake(['*' => Http::response(['data' => []])]);
        $this->assertSame(['estado' => 'ok', 'resultados' => []], app(LatTeam::class)->buscar('Título'));
        Http::assertSent(fn (Request $peticion) => $peticion['page'] === 1 && ! isset($peticion['tmdbId']));
    }

    public function test_busca_episodio_cero(): void
    {
        Http::fake(['lat-team.com/*' => Http::response(['data' => []])]);
        $this->assertSame(['estado' => 'ok', 'resultados' => []], app(LatTeam::class)->buscar('Serie', 42, 0, 0));
        Http::assertSent(fn (Request $peticion) => str_starts_with($peticion->url(), 'https://lat-team.com/')
            && $peticion['seasonNumber'] === 0 && $peticion['episodeNumber'] === 0);
        Http::assertSentCount(1);
    }

    #[DataProvider('tokensAusentes')]
    public function test_sin_token_no_hace_solicitudes(?string $token): void
    {
        config(['services.lat_team.token' => $token]);
        Http::fake();
        $this->assertSame(['estado' => 'sin_configurar', 'resultados' => []], app(LatTeam::class)->buscar('Título'));
        Http::assertNothingSent();
    }

    public static function tokensAusentes(): array
    {
        return [[null], [''], ['  ']];
    }

    #[DataProvider('parametrosInvalidos')]
    public function test_rechaza_parametros_invalidos(array $parametros): void
    {
        Http::fake();
        try {
            app(LatTeam::class)->buscar(...$parametros);
            $this->fail('Se esperaba una excepción.');
        } catch (InvalidArgumentException $error) {
            $this->assertSame('Parámetros de búsqueda inválidos.', $error->getMessage());
            Http::assertNothingSent();
        }
    }

    public static function parametrosInvalidos(): array
    {
        return [[[' ']], [[str_repeat('a', 201)]], [["a\nb"]], [['a', 0]], [['a', -1]], [['a', null, -1]], [['a', null, 1000]], [['a', null, null, 1]], [['a', null, null, 0]], [['a', null, 1, -1]], [['a', null, 1, 1000]], [['a', null, null, null, 0]], [['a', null, null, null, 11]]];
    }

    #[DataProvider('erroresHttp')]
    public function test_errores_http_no_filtran_datos(int $codigo, string $estado): void
    {
        Http::fake(['*' => Http::response('token-privado passkey-privada tracker', $codigo)]);
        $this->assertSame(['estado' => $estado, 'resultados' => []], app(LatTeam::class)->buscar('Título'));
    }

    public static function erroresHttp(): array
    {
        return [[401, 'credenciales_invalidas'], [403, 'credenciales_invalidas'], [429, 'limite_excedido'], [500, 'no_disponible'], [302, 'no_disponible']];
    }

    public function test_error_conexion_no_filtra_mensaje(): void
    {
        Http::fake(['*' => Http::failedConnection('token-privado passkey-privada')]);
        $this->assertSame(['estado' => 'no_disponible', 'resultados' => []], app(LatTeam::class)->buscar('Título'));
    }

    #[DataProvider('respuestasInvalidas')]
    public function test_rechaza_respuestas_invalidas(mixed $datos): void
    {
        Http::fake(['*' => Http::response($datos)]);
        $this->assertSame(['estado' => 'respuesta_invalida', 'resultados' => []], app(LatTeam::class)->buscar('Título'));
    }

    public static function respuestasInvalidas(): array
    {
        $fila = fn ($id, $nombre, $url) => ['data' => [['id' => $id, 'attributes' => ['name' => $nombre, 'download_link' => $url]]]];

        return [
            ['no json'], [['data' => 'incorrecto']], [['data' => ['a' => 1]]], [['data' => array_fill(0, 101, [])]],
            [$fila('0', 'Título', 'https://lat-team.com/a')], [$fila('../1', 'Título', 'https://lat-team.com/a')],
            [$fila('1', ' ', 'https://lat-team.com/a')], [$fila('1', 'token-privado', 'https://lat-team.com/a')],
            [$fila('1', 'Título', 'http://lat-team.com/a')], [$fila('1', 'Título', 'https://lat-team.com.evil.test/a')],
            [$fila('1', 'Título', 'https://lat-team.com@evil.test/a')], [$fila('1', 'Título', 'https://lat-team.com:443/a')],
            [$fila('1', 'Título', 'https://lat-team.com/a#secreto')], [$fila('1', 'Título', null)],
        ];
    }
}
