<?php

namespace Tests\Feature;

use Carbon\Carbon;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class EstrenosSemanaTest extends TestCase
{
    private const RUTA = '/catalogo/estrenos-semana';

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.tmdb.key' => 'clave-de-prueba', 'cache.default' => 'array']);
        Http::preventStrayRequests();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function pelicula(int $id, string $titulo, string $fecha, array $extra = []): array
    {
        return array_merge(['id' => $id, 'title' => $titulo, 'release_date' => $fecha], $extra);
    }

    private function serie(int $id, string $nombre, ?array $episodio): array
    {
        return ['id' => $id, 'name' => $nombre, 'next_episode_to_air' => $episodio];
    }

    public function test_combina_y_filtra_estrenos_y_episodios_de_la_semana(): void
    {
        Carbon::setTestNow(Carbon::create(2026, 11, 24, 12, 0, 0, 'Europe/Madrid'));
        Http::fake([
            '*/movie/upcoming*' => Http::response(['results' => [
                $this->pelicula(1, 'Estreno de hoy', '2026-11-24', ['poster_path' => '/hoy.jpg']),
                $this->pelicula(2, 'Estreno del domingo', '2026-11-29'),
                $this->pelicula(3, 'Fuera de semana', '2026-11-30'),
                $this->pelicula(4, 'Ya estrenada', '2026-11-23'),
                $this->pelicula(5, 'Adulto', '2026-11-25', ['adult' => true]),
                $this->pelicula(6, 'Vídeo', '2026-11-25', ['video' => true]),
                $this->pelicula(7, 'Fecha imposible', '2026-02-30'),
                $this->pelicula(8, 'Identificador no entero', '2026-11-25', ['id' => 'x']),
            ]]),
            '*/tv/10*' => Http::response($this->serie(10, 'Serie de hoy', [
                'season_number' => 2, 'episode_number' => 5, 'name' => 'El episodio', 'air_date' => '2026-11-26',
            ])),
            '*/tv/11*' => Http::response($this->serie(11, 'Serie fuera de semana', [
                'season_number' => 1, 'episode_number' => 1, 'air_date' => '2026-11-30',
            ])),
            '*/tv/12*' => Http::response($this->serie(12, 'Serie sin episodio', null)),
        ]);

        $respuesta = $this->getJson(self::RUTA.'?series=10,10,11,12,%,x')->assertOk()
            ->assertJsonPath('desde', '2026-11-24')->assertJsonPath('hasta', '2026-11-29')
            ->assertJsonPath('total_resultados', 3)->assertJsonCount(3, 'resultados')
            ->assertJsonPath('resultados.0.id', 1)->assertJsonPath('resultados.0.etiqueta', 'Estreno · Hoy')
            ->assertJsonPath('resultados.1.id', 10)->assertJsonPath('resultados.1.tipo', 'serie')
            ->assertJsonPath('resultados.1.etiqueta', 'T2 E5 · Jueves 26 nov')
            ->assertJsonPath('resultados.1.episodio_nombre', 'El episodio')
            ->assertJsonPath('resultados.2.id', 2)->assertJsonPath('resultados.2.etiqueta', 'Estreno · Domingo 29 nov');

        $this->assertTrue($respuesta->headers->hasCacheControlDirective('private'));
        $this->assertTrue($respuesta->headers->hasCacheControlDirective('no-store'));
        Http::assertSent(fn (Request $peticion): bool => str_starts_with($peticion->url(), 'https://api.themoviedb.org/3/movie/upcoming?')
            && $peticion['language'] === 'es-ES' && $peticion['region'] === 'ES' && $peticion['page'] == 1);
        Http::assertSent(fn (Request $peticion): bool => str_contains($peticion->url(), '/tv/10?') && $peticion['language'] === 'es-ES');
        Http::assertSentCount(4);
    }

    public function test_acepta_como_mucho_veinte_series_y_descarta_identificadores_no_validos(): void
    {
        Carbon::setTestNow(Carbon::create(2026, 11, 24, 12, 0, 0, 'Europe/Madrid'));
        Http::fake([
            '*/movie/upcoming*' => Http::response(['results' => []]),
            '*/tv/*' => function (Request $peticion) {
                preg_match('~/tv/([1-9][0-9]*)~', $peticion->url(), $coincidencia);

                return Http::response($this->serie((int) $coincidencia[1], 'Serie', null));
            },
        ]);

        $series = implode(',', [...range(1, 25), 'x', '0', '9999999999999']);
        $this->getJson(self::RUTA.'?series='.$series)->assertOk()->assertJsonPath('total_resultados', 0);
        Http::assertSent(fn (Request $peticion): bool => str_contains($peticion->url(), '/tv/20?'));
        Http::assertSentCount(21);
    }

    public function test_cachea_las_consultas_publicas_seis_horas_y_las_renueva_despues(): void
    {
        $ahora = Carbon::create(2026, 11, 24, 12, 0, 0, 'Europe/Madrid');
        Carbon::setTestNow($ahora);
        Http::fake([
            '*/movie/upcoming*' => Http::response(['results' => [
                $this->pelicula(1, 'Estreno', '2026-11-25'),
            ]]),
            '*/tv/9*' => Http::response($this->serie(9, 'Serie', [
                'season_number' => 1, 'episode_number' => 2, 'air_date' => '2026-11-26',
            ])),
        ]);

        $this->getJson(self::RUTA.'?series=9')->assertOk()->assertJsonCount(2, 'resultados');
        $this->getJson(self::RUTA.'?series=9')->assertOk()->assertJsonCount(2, 'resultados');
        Http::assertSentCount(2);

        Carbon::setTestNow($ahora->copy()->addHours(6)->addMinute());
        $this->getJson(self::RUTA.'?series=9')->assertOk()->assertJsonCount(2, 'resultados');
        Http::assertSentCount(4);
    }

    public function test_un_fallo_de_tmdb_deja_la_fila_vacia_sin_romper_el_inicio(): void
    {
        Carbon::setTestNow(Carbon::create(2026, 11, 24, 12, 0, 0, 'Europe/Madrid'));
        Http::fake([
            '*/movie/upcoming*' => Http::response([], 500),
            '*/tv/9*' => Http::response([], 500),
        ]);

        $this->getJson(self::RUTA.'?series=9')->assertOk()->assertJsonPath('total_resultados', 0)
            ->assertJsonCount(0, 'resultados');
    }

    public function test_sin_clave_devuelve_503(): void
    {
        config(['services.tmdb.key' => '']);
        $this->getJson(self::RUTA)->assertStatus(503);
        Http::assertNothingSent();
    }
}
