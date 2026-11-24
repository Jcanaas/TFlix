<?php

namespace Tests\Feature;

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class FilasCatalogoTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['services.tmdb.key' => 'clave-de-prueba']);
        Http::preventStrayRequests();
    }

    public function test_fila_de_genero_usa_discover_con_el_genero_y_normaliza(): void
    {
        Http::fake(['api.themoviedb.org/*' => Http::response(['results' => [
            ['id' => 1, 'title' => 'Peli', 'poster_path' => '/a.jpg', 'release_date' => '2024-01-01'],
            ['id' => 2, 'title' => 'Otra'],
        ]])]);

        $this->getJson('/catalogo/filas/terror')->assertOk()->assertExactJson([
            'pagina' => 1, 'total_paginas' => 1, 'total_resultados' => 2,
            'resultados' => [
                ['id' => 1, 'tipo' => 'pelicula', 'titulo' => 'Peli', 'poster' => '/a.jpg', 'fecha_estreno' => '2024-01-01'],
                ['id' => 2, 'tipo' => 'pelicula', 'titulo' => 'Otra', 'poster' => null, 'fecha_estreno' => null],
            ],
        ])->assertDontSee('clave-de-prueba');
        Http::assertSent(fn (Request $p) => str_starts_with($p->url(), 'https://api.themoviedb.org/3/discover/movie?')
            && $p['with_genres'] === 27 && $p['language'] === 'es-ES' && $p['api_key'] === 'clave-de-prueba');
        Http::assertSentCount(1);
    }

    public function test_series_populares_devuelve_series(): void
    {
        Http::fake(['api.themoviedb.org/*' => Http::response(['results' => [['id' => 9, 'name' => 'Serie', 'first_air_date' => '2020-05-05']]])]);

        $this->getJson('/catalogo/filas/series-populares')->assertOk()
            ->assertJsonPath('resultados.0.tipo', 'serie')->assertJsonPath('resultados.0.titulo', 'Serie');
        Http::assertSent(fn (Request $p) => str_starts_with($p->url(), 'https://api.themoviedb.org/3/tv/popular?'));
    }

    public function test_clave_desconocida_devuelve_404(): void
    {
        $this->getJson('/catalogo/filas/otra')->assertStatus(404);
    }

    public function test_elemento_mal_formado_devuelve_502(): void
    {
        Http::fake(['api.themoviedb.org/*' => Http::response(['results' => [['id' => 'x', 'title' => 'Mal']]])]);
        $this->getJson('/catalogo/filas/accion')->assertStatus(502);
    }

    public function test_fallo_de_tmdb_devuelve_502(): void
    {
        Http::fake(['api.themoviedb.org/*' => Http::response([], 500)]);
        $this->getJson('/catalogo/filas/accion')->assertStatus(502);
    }

    public function test_sin_clave_devuelve_503(): void
    {
        config(['services.tmdb.key' => '']);
        $this->getJson('/catalogo/filas/accion')->assertStatus(503);
    }
}
