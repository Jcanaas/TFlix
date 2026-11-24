<?php

namespace Tests\Feature;

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class CatalogoTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config(['services.tmdb.key' => 'clave-de-prueba']);
        Http::preventStrayRequests();
    }

    public function test_devuelve_peliculas_y_consulta_tmdb_en_espanol(): void
    {
        Http::fake(['api.themoviedb.org/*' => Http::response([
            'page' => 2, 'total_pages' => 600, 'total_results' => 12000,
            'results' => [[
                'id' => 42, 'title' => 'Película', 'overview' => 'Sinopsis',
                'release_date' => '2025-01-01', 'poster_path' => '/poster.jpg', 'api_key' => 'clave-de-prueba',
            ]],
        ])]);

        $this->getJson('/catalogo/peliculas?pagina=2')->assertOk()->assertExactJson([
            'pagina' => 2, 'total_paginas' => 600, 'total_resultados' => 12000,
            'peliculas' => [['id' => 42, 'titulo' => 'Película', 'sinopsis' => 'Sinopsis', 'fecha_estreno' => '2025-01-01', 'poster' => '/poster.jpg']],
        ])->assertDontSee('clave-de-prueba');

        Http::assertSent(fn (Request $peticion) => $peticion->method() === 'GET'
            && str_starts_with($peticion->url(), 'https://api.themoviedb.org/3/movie/popular?')
            && $peticion['page'] === 2 && $peticion['language'] === 'es-ES'
            && $peticion['api_key'] === 'clave-de-prueba');
        Http::assertSentCount(1);
    }

    public function test_pagina_por_defecto_y_campos_opcionales(): void
    {
        Http::fake(['*' => Http::response(['page' => 1, 'total_pages' => 1, 'total_results' => 1, 'results' => [['id' => 1, 'title' => 'Título']]])]);

        $this->getJson('/catalogo/peliculas')->assertOk()->assertJsonPath('peliculas.0.poster', null)->assertJsonPath('peliculas.0.sinopsis', null)->assertJsonPath('peliculas.0.fecha_estreno', null);
        Http::assertSent(fn (Request $peticion) => $peticion['page'] === 1);
    }

    public function test_los_filtros_se_envian_al_endpoint_de_descubrimiento(): void
    {
        Http::fake(['api.themoviedb.org/3/discover/movie?*' => Http::response([
            'page' => 3, 'total_pages' => 4, 'total_results' => 1, 'results' => [['id' => 42, 'title' => 'Acción']],
        ])]);

        $this->getJson('/catalogo/peliculas?pagina=3&genero=28&anio=2024&nota=7.5')->assertOk()
            ->assertJsonPath('peliculas.0.titulo', 'Acción')->assertJsonPath('pagina', 3);
        Http::assertSent(fn (Request $peticion) => str_contains($peticion->url(), '/discover/movie?')
            && $peticion['page'] === 3 && $peticion['with_genres'] === 28
            && $peticion['primary_release_year'] === 2024 && $peticion['vote_average.gte'] === 7.5);
    }

    public function test_rechaza_filtros_no_validos_antes_de_consultar_tmdb(): void
    {
        Http::fake();
        foreach (['genero[]=28', 'genero=0', 'anio=1800', 'anio=3000', 'nota[]=8', 'nota=-1', 'nota=11'] as $consulta) {
            $this->getJson('/catalogo/peliculas?'.$consulta)->assertUnprocessable();
        }
        Http::assertNothingSent();
    }

    public function test_acepta_ultima_pagina_y_lista_vacia(): void
    {
        Http::fake(['*' => Http::response(['page' => 500, 'total_pages' => 500, 'total_results' => 0, 'results' => []])]);
        $this->getJson('/catalogo/peliculas?pagina=500')->assertOk()->assertJsonPath('peliculas', []);
        Http::assertSent(fn (Request $peticion) => $peticion['page'] === 500);
    }

    #[DataProvider('paginasInvalidas')]
    public function test_rechaza_paginas_invalidas(string $consulta): void
    {
        Http::fake();
        $this->getJson('/catalogo/peliculas?'.$consulta)->assertUnprocessable()->assertJsonStructure(['error']);
        Http::assertNothingSent();
    }

    public static function paginasInvalidas(): array
    {
        return [['pagina=0'], ['pagina=501'], ['pagina=-1'], ['pagina=1.5'], ['pagina=abc'], ['pagina='], ['pagina[]=1'], ['pagina=999999999999999999999999']];
    }

    #[DataProvider('clavesAusentes')]
    public function test_clave_ausente_no_contacta_tmdb(?string $clave): void
    {
        config(['services.tmdb.key' => $clave]);
        Http::fake();
        $this->getJson('/catalogo/peliculas')->assertStatus(503)->assertJsonStructure(['error']);
        Http::assertNothingSent();
    }

    public static function clavesAusentes(): array
    {
        return [[null], [''], ['   ']];
    }

    #[DataProvider('respuestasInvalidas')]
    public function test_controla_errores_y_respuestas_invalidas(mixed $cuerpo, int $estado): void
    {
        Http::fake(['*' => Http::response($cuerpo, $estado)]);
        $this->getJson('/catalogo/peliculas')->assertStatus(502)->assertJsonStructure(['error'])->assertDontSee('clave-de-prueba');
    }

    public static function respuestasInvalidas(): array
    {
        return [
            [['status_message' => 'clave-de-prueba'], 401],
            [['error' => 'clave-de-prueba'], 429],
            [['error' => 'clave-de-prueba'], 500],
            ['no es json', 200],
            [['page' => 1, 'results' => []], 200],
            [['page' => 1, 'total_pages' => 1, 'total_results' => 1, 'results' => [['id' => 1]]], 200],
            [['page' => 1, 'total_pages' => 1, 'total_results' => 1, 'results' => 'incorrecto'], 200],
        ];
    }

    public function test_controla_error_de_conexion(): void
    {
        Http::fake(['*' => Http::failedConnection('clave-de-prueba')]);
        $this->getJson('/catalogo/peliculas')->assertStatus(502)->assertDontSee('clave-de-prueba');
    }
}
