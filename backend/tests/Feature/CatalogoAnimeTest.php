<?php

namespace Tests\Feature;

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class CatalogoAnimeTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
    }

    public function test_busca_kitsu_sin_clave_y_normaliza_resultados(): void
    {
        Http::fake(['kitsu.io/*' => Http::response(['data' => [
            ['id' => '12345678', 'type' => 'anime', 'attributes' => ['canonicalTitle' => 'Anime', 'posterImage' => ['medium' => 'https://media.kitsu.io/anime/poster.jpg'], 'startDate' => '2024-01-01']],
            ['id' => '12345679', 'type' => 'manga', 'attributes' => ['canonicalTitle' => 'Manga']],
        ]])]);

        $this->getJson('/catalogo/anime?consulta=One%20Piece')->assertOk()->assertExactJson([
            'pagina' => 1, 'total_paginas' => 1, 'total_resultados' => 1,
            'resultados' => [[
                'id' => '12345678', 'tipo' => 'serie', 'catalogo' => 'anime', 'titulo' => 'Anime',
                'poster' => 'https://media.kitsu.io/anime/poster.jpg', 'fecha_estreno' => '2024-01-01',
            ]],
        ]);
        Http::assertSent(fn (Request $peticion) => str_starts_with($peticion->url(), 'https://kitsu.io/api/edge/anime?')
            && str_contains($peticion->url(), 'filter%5Btext%5D=One%20Piece') && str_contains($peticion->url(), 'page%5Blimit%5D=20'));
        Http::assertSentCount(1);
    }

    public function test_detalle_temporada_y_episodios_kitsu(): void
    {
        Http::fake(['kitsu.io/*' => Http::response(['data' => [
            'id' => '12345678', 'type' => 'anime', 'attributes' => [
                'canonicalTitle' => 'Anime', 'posterImage' => ['medium' => 'https://media.kitsu.io/anime/poster.jpg'],
                'synopsis' => 'Sinopsis', 'startDate' => '2024-01-01', 'episodeCount' => 2,
            ],
        ]])]);

        $this->getJson('/catalogo/anime/detalle/12345678')->assertOk()->assertExactJson([
            'tipo' => 'serie', 'catalogo' => 'anime', 'id' => '12345678', 'titulo' => 'Anime',
            'poster' => 'https://media.kitsu.io/anime/poster.jpg', 'sinopsis' => 'Sinopsis',
            'fecha_estreno' => '2024-01-01', 'temporadas' => [['numero' => 1, 'nombre' => 'Temporada 1']],
        ]);
        $this->getJson('/catalogo/anime/detalle/12345678/temporadas/1')->assertOk()->assertExactJson([
            'numero' => 1, 'episodios' => [['numero' => 1, 'nombre' => null], ['numero' => 2, 'nombre' => null]],
        ]);
        Http::assertSentCount(2);
    }

    public function test_rechaza_identificadores_invalidos_sin_peticion(): void
    {
        Http::fake();
        $this->getJson('/catalogo/anime/detalle/tt12345678')->assertStatus(422);
        $this->getJson('/catalogo/anime/detalle/12345678/temporadas/-1')->assertStatus(422);
        $this->getJson('/catalogo/anime?consulta=%20')->assertStatus(422);
        Http::assertNothingSent();
    }

    public function test_no_publica_poster_de_host_arbitrario(): void
    {
        Http::fake(['kitsu.io/*' => Http::response(['data' => [
            ['id' => '12345678', 'type' => 'anime', 'attributes' => ['canonicalTitle' => 'Anime', 'posterImage' => ['medium' => 'https://evil.example/poster.jpg']]],
        ]])]);
        $this->getJson('/catalogo/anime?consulta=anime')->assertOk()->assertJsonPath('resultados.0.poster', null);
    }

    public function test_tendencia_de_anime_consulta_kitsu_y_normaliza(): void
    {
        Http::fake(['kitsu.io/*' => Http::response(['data' => [
            ['id' => '1', 'type' => 'anime', 'attributes' => ['canonicalTitle' => 'Popular', 'posterImage' => ['medium' => 'https://media.kitsu.app/p.jpg']]],
            ['id' => 'mal', 'type' => 'anime', 'attributes' => ['canonicalTitle' => 'Id roto']],
        ]])]);

        $this->getJson('/catalogo/anime-tendencia')->assertOk()->assertExactJson([
            'pagina' => 1, 'total_paginas' => 1, 'total_resultados' => 1,
            'resultados' => [['id' => '1', 'tipo' => 'serie', 'catalogo' => 'anime', 'titulo' => 'Popular', 'poster' => 'https://media.kitsu.app/p.jpg', 'fecha_estreno' => null]],
        ]);
        Http::assertSent(fn (Request $p) => str_starts_with($p->url(), 'https://kitsu.io/api/edge/trending/anime'));
    }

    public function test_tendencia_de_anime_falla_con_502_si_kitsu_no_responde(): void
    {
        Http::fake(['kitsu.io/*' => Http::response([], 503)]);
        $this->getJson('/catalogo/anime-tendencia')->assertStatus(502);
    }

    public function test_kitsu_se_consulta_con_el_tipo_json_api_que_exige(): void
    {
        Http::fake(['kitsu.io/*' => Http::response(['data' => [
            'id' => '12345678', 'type' => 'anime', 'attributes' => ['canonicalTitle' => 'Anime', 'episodeCount' => 2],
        ]])]);

        $this->getJson('/catalogo/anime/detalle/12345678')->assertOk();
        $this->getJson('/catalogo/anime/detalle/12345678/temporadas/1')->assertOk();
        Http::assertSentCount(2);
        Http::assertSent(fn (Request $p) => $p->hasHeader('Accept', 'application/vnd.api+json'));
    }
}
