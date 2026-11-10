<?php

namespace Tests\Feature;

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class DetalleCatalogoTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['services.tmdb.key' => 'clave-de-prueba']);
        Http::preventStrayRequests();
    }

    #[DataProvider('detalles')]
    public function test_detalle_y_peticion_tmdb(string $ruta, string $destino, array $datos, array $esperado): void
    {
        Http::fake(['api.themoviedb.org/*' => Http::response($datos + ['api_key' => 'clave-de-prueba'])]);
        $this->getJson($ruta)->assertOk()->assertExactJson($esperado)->assertDontSee('clave-de-prueba');
        Http::assertSent(fn (Request $peticion) => $peticion->method() === 'GET'
            && str_starts_with($peticion->url(), 'https://api.themoviedb.org/3/'.$destino.'?')
            && $peticion['language'] === 'es-ES' && $peticion['api_key'] === 'clave-de-prueba');
        Http::assertSentCount(1);
    }

    public static function detalles(): array
    {
        return [
            ['/catalogo/detalle/pelicula/42', 'movie/42', ['id' => 42, 'title' => 'Película', 'poster_path' => '/a.jpg', 'overview' => 'Sinopsis', 'release_date' => '2024-01-01'], ['tipo' => 'pelicula', 'id' => 42, 'titulo' => 'Película', 'poster' => '/a.jpg', 'sinopsis' => 'Sinopsis', 'fecha_estreno' => '2024-01-01', 'temporadas' => []]],
            ['/catalogo/detalle/serie/7', 'tv/7', ['id' => 7, 'name' => 'Serie', 'seasons' => [['season_number' => 0, 'name' => 'Especiales'], ['season_number' => 1]]], ['tipo' => 'serie', 'id' => 7, 'titulo' => 'Serie', 'poster' => null, 'sinopsis' => null, 'fecha_estreno' => null, 'temporadas' => [['numero' => 0, 'nombre' => 'Especiales'], ['numero' => 1, 'nombre' => null]]]],
            ['/catalogo/detalle/serie/7/temporadas/0', 'tv/7/season/0', ['season_number' => 0, 'episodes' => [['episode_number' => 1, 'name' => 'Inicio'], ['episode_number' => 2]]], ['numero' => 0, 'episodios' => [['numero' => 1, 'nombre' => 'Inicio'], ['numero' => 2, 'nombre' => null]]]],
            ['/catalogo/detalle/serie/7/temporadas/1', 'tv/7/season/1', ['season_number' => 1], ['numero' => 1, 'episodios' => []]],
        ];
    }

    #[DataProvider('rutasInvalidas')]
    public function test_valida_ruta_antes_de_contactar(string $ruta): void
    {
        Http::fake();
        $this->getJson($ruta)->assertStatus(422)->assertJsonStructure(['error']);
        Http::assertNothingSent();
    }

    public static function rutasInvalidas(): array
    {
        return array_map(fn ($ruta) => [$ruta], [
            '/catalogo/detalle/otro/1', '/catalogo/detalle/pelicula/0', '/catalogo/detalle/serie/-1',
            '/catalogo/detalle/serie/1.5', '/catalogo/detalle/serie/01', '/catalogo/detalle/serie/99999999999999999999999',
            '/catalogo/detalle/serie/1/temporadas/-1', '/catalogo/detalle/serie/1/temporadas/1.5',
            '/catalogo/detalle/serie/1/temporadas/99999999999999999999999',
        ]);
    }

    #[DataProvider('rutasValidas')]
    public function test_clave_ausente_conexion_y_errores(string $ruta): void
    {
        Http::fake();
        foreach ([null, '', '  '] as $clave) {
            config(['services.tmdb.key' => $clave]);
            $this->getJson($ruta)->assertStatus(503)->assertExactJson(['error' => 'El catálogo no está configurado.']);
        }
        Http::assertNothingSent();
        config(['services.tmdb.key' => 'clave-de-prueba']);
        Http::fake(['*' => Http::failedConnection('clave-de-prueba')]);
        $this->getJson($ruta)->assertStatus(502)->assertDontSee('clave-de-prueba');
    }

    public static function rutasValidas(): array
    {
        return [['/catalogo/detalle/pelicula/1'], ['/catalogo/detalle/serie/1'], ['/catalogo/detalle/serie/1/temporadas/0']];
    }

    #[DataProvider('rutasValidas')]
    public function test_errores_http_no_exponen_datos(string $ruta): void
    {
        Http::fake(['*' => Http::sequence()
            ->push(['mensaje' => 'clave-de-prueba'], 404)
            ->push(['mensaje' => 'clave-de-prueba'], 401)
            ->push(['mensaje' => 'clave-de-prueba'], 429)
            ->push(['mensaje' => 'clave-de-prueba'], 500)]);
        foreach ([404 => 404, 401 => 502, 429 => 502, 500 => 502] as $remoto => $esperado) {
            $this->getJson($ruta)->assertStatus($esperado)->assertJsonStructure(['error'])->assertDontSee('clave-de-prueba');
        }
    }

    #[DataProvider('datosInvalidos')]
    public function test_rechaza_respuestas_malformadas(string $ruta, mixed $datos): void
    {
        Http::fake(['*' => Http::response($datos)]);
        $this->getJson($ruta)->assertStatus(502)->assertExactJson(['error' => 'El catálogo no está disponible temporalmente.'])->assertDontSee('clave-de-prueba');
    }

    public static function datosInvalidos(): array
    {
        $peli = '/catalogo/detalle/pelicula/1';
        $serie = '/catalogo/detalle/serie/1';
        $temporada = '/catalogo/detalle/serie/1/temporadas/0';

        return [
            [$peli, 'no json'], [$peli, '[]'], [$peli, ['id' => 2, 'title' => 'Título']],
            [$peli, ['id' => '1', 'title' => 'Título']], [$peli, ['id' => 1, 'title' => ' ']],
            [$peli, ['id' => 1, 'title' => 'Título', 'overview' => []]],
            [$peli, ['id' => 1, 'title' => 'Título', 'poster_path' => 4]],
            [$peli, ['id' => 1, 'title' => 'Título', 'release_date' => false]],
            [$serie, '{"id":1,"name":"Serie","seasons":{}}'],
            [$serie, ['id' => 1, 'name' => 'Serie', 'seasons' => [['season_number' => -1]]]],
            [$serie, ['id' => 1, 'name' => 'Serie', 'seasons' => [['season_number' => 1, 'name' => []]]]],
            [$temporada, ['season_number' => 1, 'episodes' => []]],
            [$temporada, '{"season_number":0,"episodes":{}}'],
            [$temporada, ['season_number' => 0, 'episodes' => [['episode_number' => '1']]]],
            [$temporada, ['season_number' => 0, 'episodes' => [['episode_number' => 1, 'name' => false]]]],
        ];
    }
}
