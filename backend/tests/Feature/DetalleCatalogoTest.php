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

    public function test_detalle_incluye_fondo_y_el_trailer_oficial_de_youtube(): void
    {
        Http::fake(['api.themoviedb.org/*' => Http::response([
            'id' => 42, 'title' => 'Película', 'backdrop_path' => '/fondo.jpg',
            'videos' => ['results' => [
                ['site' => 'Vimeo', 'type' => 'Trailer', 'key' => 'vimeo12345'],
                ['site' => 'YouTube', 'type' => 'Teaser', 'key' => 'teaser1234'],
                ['site' => 'YouTube', 'type' => 'Trailer', 'key' => 'extra_1234', 'official' => false],
                ['site' => 'YouTube', 'type' => 'Trailer', 'key' => 'oficial123', 'official' => true],
                ['site' => 'YouTube', 'type' => 'Trailer', 'key' => '<script>'],
            ]],
        ])]);

        $this->getJson('/catalogo/detalle/pelicula/42')->assertOk()
            ->assertJsonPath('fondo', '/fondo.jpg')->assertJsonPath('trailer', 'oficial123');
        Http::assertSent(fn (Request $peticion) => str_starts_with($peticion['append_to_response'], 'videos,credits,recommendations,images,'));
    }

    public function test_detalle_sin_trailer_valido_devuelve_null(): void
    {
        Http::fake(['api.themoviedb.org/*' => Http::response(['id' => 42, 'title' => 'P', 'videos' => ['results' => [['site' => 'YouTube', 'type' => 'Trailer', 'key' => 'no valido']]]])]);
        $this->getJson('/catalogo/detalle/pelicula/42')->assertOk()->assertJsonPath('trailer', null)->assertJsonPath('fondo', null);
    }

    public function test_detalle_rechaza_un_fondo_no_textual(): void
    {
        Http::fake(['api.themoviedb.org/*' => Http::response(['id' => 42, 'title' => 'P', 'backdrop_path' => 5])]);
        $this->getJson('/catalogo/detalle/pelicula/42')->assertStatus(502);
    }

    public function test_detalle_incluye_ficha_reparto_y_direccion(): void
    {
        $reparto = [];
        for ($i = 1; $i <= 20; $i++) {
            $reparto[] = ['id' => $i, 'name' => "Actor $i", 'character' => $i === 1 ? 'Cobb' : '', 'profile_path' => $i === 1 ? '/a.jpg' : null];
        }
        Http::fake(['api.themoviedb.org/*' => Http::response([
            'id' => 42, 'title' => 'Origen', 'runtime' => 148, 'vote_average' => 8.364, 'vote_count' => 100,
            'genres' => [['id' => 1, 'name' => 'Acción'], ['id' => 2, 'name' => ' '], 'roto'],
            'credits' => ['cast' => [...$reparto, 'basura', ['id' => 'x', 'name' => 'Mal']], 'crew' => [
                ['id' => 99, 'name' => 'Christopher Nolan', 'job' => 'Director'], ['id' => 98, 'name' => 'Otro', 'job' => 'Producer'], ['id' => 99, 'name' => 'Christopher Nolan', 'job' => 'Director'],
            ]],
        ])]);

        $r = $this->getJson('/catalogo/detalle/pelicula/42')->assertOk()
            ->assertJsonPath('duracion', 148)->assertJsonPath('valoracion', 8.4)->assertJsonPath('generos', ['Acción'])
            ->assertJsonPath('direccion', [['id' => 99, 'nombre' => 'Christopher Nolan']])
            ->assertJsonCount(14, 'reparto')->assertJsonPath('reparto.0', ['id' => 1, 'nombre' => 'Actor 1', 'personaje' => 'Cobb', 'foto' => '/a.jpg'])
            ->assertJsonPath('reparto.1.personaje', null);
        $this->assertNotContains('Producer', array_column($r->json('direccion'), 'nombre'));
    }

    public function test_detalle_de_serie_usa_creadores_y_duracion_del_episodio(): void
    {
        Http::fake(['api.themoviedb.org/*' => Http::response([
            'id' => 7, 'name' => 'Serie', 'episode_run_time' => [45], 'created_by' => [['id' => 5, 'name' => 'Creadora']], 'vote_average' => 0, 'vote_count' => 0,
        ])]);
        $this->getJson('/catalogo/detalle/serie/7')->assertOk()->assertJsonPath('duracion', 45)->assertJsonPath('valoracion', null)
            ->assertJsonPath('direccion', [['id' => 5, 'nombre' => 'Creadora']]);
    }

    public function test_la_ficha_de_persona_separa_actuacion_y_direccion(): void
    {
        Http::fake(['api.themoviedb.org/*' => Http::response([
            'id' => 525, 'name' => ' Christopher Nolan ', 'known_for_department' => 'Directing', 'profile_path' => '/n.jpg', 'biography' => 'Cineasta.',
            'birthday' => '1970-07-30', 'place_of_birth' => 'Londres',
            'combined_credits' => [
                'cast' => [
                    ['id' => 1, 'media_type' => 'movie', 'title' => 'Película A', 'character' => 'Él mismo', 'release_date' => '2020-01-01', 'popularity' => 5],
                    ['id' => 1, 'media_type' => 'movie', 'title' => 'Película A', 'popularity' => 5],
                    ['id' => 2, 'media_type' => 'tv', 'name' => 'Serie B', 'first_air_date' => 'mal', 'poster_path' => '/b.jpg', 'popularity' => 50],
                    ['id' => 3, 'media_type' => 'person', 'name' => 'No es un título'],
                ],
                'crew' => [
                    ['id' => 10, 'media_type' => 'movie', 'title' => 'Origen', 'job' => 'Director', 'popularity' => 90],
                    ['id' => 11, 'media_type' => 'movie', 'title' => 'Producida', 'job' => 'Producer', 'popularity' => 99],
                ],
            ],
        ])]);

        $this->getJson('/catalogo/persona/525')->assertOk()
            ->assertJsonPath('nombre', 'Christopher Nolan')->assertJsonPath('rol', 'direccion')->assertJsonPath('nacimiento', '1970-07-30')
            ->assertJsonCount(2, 'actuacion')->assertJsonPath('actuacion.0.titulo', 'Serie B')->assertJsonPath('actuacion.0.tipo', 'serie')
            ->assertJsonPath('actuacion.0.fecha_estreno', null)->assertJsonPath('actuacion.1.personaje', 'Él mismo')
            ->assertJsonCount(1, 'direccion')->assertJsonPath('direccion.0.titulo', 'Origen')->assertJsonMissingPath('actuacion.0.popularidad');
        Http::assertSent(fn (Request $p) => str_starts_with($p->url(), 'https://api.themoviedb.org/3/person/525?') && $p['append_to_response'] === 'combined_credits');
    }

    public function test_persona_valida_ruta_y_respuestas(): void
    {
        // Sin Http::fake: cualquier petición saliente haría fallar la prueba (preventStrayRequests).
        $this->getJson('/catalogo/persona/0')->assertStatus(422);
        $this->getJson('/catalogo/persona/abc')->assertStatus(422);
        Http::fake(['*' => Http::sequence()->push(['id' => 2, 'name' => 'X'])->push('no json')->push(['mensaje' => 'x'], 404)]);
        $this->getJson('/catalogo/persona/1')->assertStatus(502);
        $this->getJson('/catalogo/persona/1')->assertStatus(502);
        $this->getJson('/catalogo/persona/1')->assertStatus(404);
    }

    public function test_detalle_incluye_eslogan_edad_saga_recomendadas_extras_y_galeria(): void
    {
        Http::fake(['api.themoviedb.org/*' => Http::response([
            'id' => 42, 'title' => 'Batman Begins', 'tagline' => ' Cree en el miedo ',
            'belongs_to_collection' => ['id' => 263, 'name' => 'Trilogía de Batman'],
            'release_dates' => ['results' => [
                ['iso_3166_1' => 'US', 'release_dates' => [['certification' => 'PG-13']]],
                ['iso_3166_1' => 'ES', 'release_dates' => [['certification' => ''], ['certification' => '12']]],
            ]],
            'recommendations' => ['results' => [
                ['id' => 9, 'title' => 'Origen', 'poster_path' => '/o.jpg', 'release_date' => '2010-07-16'], ['id' => 10], 'roto',
            ]],
            'videos' => ['results' => [
                ['site' => 'YouTube', 'type' => 'Trailer', 'key' => 'oficial123', 'official' => true, 'name' => 'Tráiler'],
                ['site' => 'YouTube', 'type' => 'Clip', 'key' => 'escena1234', 'name' => 'Escena'],
                ['site' => 'YouTube', 'type' => 'Bloopers', 'key' => 'noadmitido', 'name' => 'X'],
                ['site' => 'Vimeo', 'type' => 'Teaser', 'key' => 'vimeo12345', 'name' => 'V'],
            ]],
            'images' => ['backdrops' => [['file_path' => '/a.jpg'], ['file_path' => '../mal.jpg'], ['file_path' => 5]]],
        ])]);

        $this->getJson('/catalogo/detalle/pelicula/42')->assertOk()
            ->assertJsonPath('eslogan', 'Cree en el miedo')->assertJsonPath('clasificacion', '12')
            ->assertJsonPath('coleccion', ['id' => 263, 'nombre' => 'Trilogía de Batman'])
            ->assertJsonPath('recomendadas', [['id' => 9, 'tipo' => 'pelicula', 'catalogo' => 'tmdb', 'titulo' => 'Origen', 'poster' => '/o.jpg', 'fecha_estreno' => '2010-07-16']])
            ->assertJsonPath('extras', [['clave' => 'escena1234', 'nombre' => 'Escena', 'tipo' => 'Escena']])
            ->assertJsonPath('galeria', ['/a.jpg'])->assertJsonPath('estado_serie', null);
    }

    public function test_detalle_de_serie_trae_estado_proximo_episodio_y_clasificacion(): void
    {
        Http::fake(['api.themoviedb.org/*' => Http::response([
            'id' => 7, 'name' => 'Serie', 'status' => 'Returning Series',
            'next_episode_to_air' => ['season_number' => 3, 'episode_number' => 4, 'name' => 'Llega', 'air_date' => '2026-12-01'],
            'content_ratings' => ['results' => [['iso_3166_1' => 'US', 'rating' => 'TV-MA']]],
            'recommendations' => ['results' => [['id' => 8, 'name' => 'Otra serie', 'first_air_date' => '2020-01-01']]],
        ])]);

        $this->getJson('/catalogo/detalle/serie/7')->assertOk()->assertJsonPath('estado_serie', 'en emisión')
            ->assertJsonPath('proximo_episodio', ['temporada' => 3, 'episodio' => 4, 'nombre' => 'Llega', 'fecha' => '2026-12-01'])
            ->assertJsonPath('clasificacion', 'TV-MA')->assertJsonPath('recomendadas.0.tipo', 'serie');
        Http::assertSent(fn (Request $p) => str_contains($p['append_to_response'], 'content_ratings'));
    }

    public function test_la_saga_ordena_las_peliculas_por_fecha_y_valida(): void
    {
        Http::fake(['api.themoviedb.org/*' => Http::sequence()
            ->push(['id' => 263, 'name' => ' Trilogía ', 'parts' => [
                ['id' => 3, 'title' => 'Tercera', 'release_date' => '2012-07-20'], ['id' => 9, 'title' => 'Sin fecha'],
                ['id' => 1, 'title' => 'Primera', 'release_date' => '2005-06-15'], ['id' => 2, 'title' => 'Segunda', 'release_date' => '2008-07-18'],
            ]])
            ->push(['id' => 1, 'name' => 'Otra'])]);

        $this->getJson('/catalogo/coleccion/263')->assertOk()->assertJsonPath('nombre', 'Trilogía')
            ->assertJsonPath('peliculas.0.titulo', 'Primera')->assertJsonPath('peliculas.2.titulo', 'Tercera')->assertJsonPath('peliculas.3.titulo', 'Sin fecha')
            ->assertJsonCount(4, 'peliculas');
        $this->getJson('/catalogo/coleccion/263')->assertStatus(502);
        $this->getJson('/catalogo/coleccion/0')->assertStatus(422);
    }

    public function test_el_trailer_prefiere_el_espanol_y_pide_tambien_videos_en_ingles(): void
    {
        Http::fake(['api.themoviedb.org/*' => Http::response(['id' => 42, 'title' => 'P', 'videos' => ['results' => [
            ['site' => 'YouTube', 'type' => 'Trailer', 'key' => 'ingles1234', 'iso_639_1' => 'en', 'official' => true, 'name' => 'Trailer EN'],
            ['site' => 'YouTube', 'type' => 'Trailer', 'key' => 'espanol123', 'iso_639_1' => 'es', 'official' => false],
        ]]])]);
        $this->getJson('/catalogo/detalle/pelicula/42')->assertOk()->assertJsonPath('trailer', 'espanol123')->assertJsonPath('extras.0.clave', 'ingles1234');
        Http::assertSent(fn (Request $p) => $p['include_video_language'] === 'es,en');
    }

    public function test_el_trailer_prefiere_la_resolucion_alta_al_idioma(): void
    {
        Http::fake(['api.themoviedb.org/*' => Http::response(['id' => 42, 'title' => 'P', 'videos' => ['results' => [
            ['site' => 'YouTube', 'type' => 'Trailer', 'key' => 'espanol480', 'iso_639_1' => 'es', 'official' => true, 'size' => 480],
            ['site' => 'YouTube', 'type' => 'Trailer', 'key' => 'ingles1080', 'iso_639_1' => 'en', 'official' => true, 'size' => 1080],
        ]]])]);
        $this->getJson('/catalogo/detalle/pelicula/42')->assertOk()->assertJsonPath('trailer', 'ingles1080');
    }

    public static function detalles(): array
    {
        return [
            ['/catalogo/detalle/pelicula/42', 'movie/42', ['id' => 42, 'title' => 'Película', 'poster_path' => '/a.jpg', 'overview' => 'Sinopsis', 'release_date' => '2024-01-01'], ['tipo' => 'pelicula', 'id' => 42, 'titulo' => 'Película', 'poster' => '/a.jpg', 'fondo' => null, 'trailer' => null, 'sinopsis' => 'Sinopsis', 'fecha_estreno' => '2024-01-01', 'temporadas' => [], 'generos' => [], 'duracion' => null, 'valoracion' => null, 'direccion' => [], 'reparto' => [], 'eslogan' => null, 'clasificacion' => null, 'coleccion' => null, 'recomendadas' => [], 'extras' => [], 'galeria' => [], 'estado_serie' => null, 'proximo_episodio' => null]],
            ['/catalogo/detalle/serie/7', 'tv/7', ['id' => 7, 'name' => 'Serie', 'seasons' => [['season_number' => 0, 'name' => 'Especiales'], ['season_number' => 1]]], ['tipo' => 'serie', 'id' => 7, 'titulo' => 'Serie', 'poster' => null, 'fondo' => null, 'trailer' => null, 'sinopsis' => null, 'fecha_estreno' => null, 'temporadas' => [['numero' => 0, 'nombre' => 'Especiales'], ['numero' => 1, 'nombre' => null]], 'generos' => [], 'duracion' => null, 'valoracion' => null, 'direccion' => [], 'reparto' => [], 'eslogan' => null, 'clasificacion' => null, 'coleccion' => null, 'recomendadas' => [], 'extras' => [], 'galeria' => [], 'estado_serie' => null, 'proximo_episodio' => null]],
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
