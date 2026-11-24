<?php

namespace Tests\Feature;

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class DescubrirCatalogoTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['services.tmdb.key' => 'clave-de-prueba']);
        Http::preventStrayRequests();
    }

    #[DataProvider('rutas')]
    public function test_normaliza_tipos_filtra_personas_y_envia_parametros(string $ruta, string $destino): void
    {
        Http::fake(['api.themoviedb.org/*' => Http::response([
            'page' => 2, 'total_pages' => 600, 'total_results' => 3,
            'results' => [
                ['media_type' => 'movie', 'id' => 1, 'title' => 'El niño', 'poster_path' => '/a.jpg', 'release_date' => '2024-01-01'],
                ['media_type' => 'person', 'id' => 3, 'name' => 'Persona'],
                ['media_type' => 'tv', 'id' => 2, 'name' => '東京', 'poster_path' => null, 'first_air_date' => ''],
            ],
        ])]);

        $this->getJson($ruta.(str_contains($ruta, '?') ? '&' : '?').'pagina=2')->assertOk()->assertExactJson([
            'pagina' => 2, 'total_paginas' => 600, 'total_resultados' => 3,
            'resultados' => [
                ['id' => 1, 'tipo' => 'pelicula', 'titulo' => 'El niño', 'poster' => '/a.jpg', 'fecha_estreno' => '2024-01-01'],
                ['id' => 2, 'tipo' => 'serie', 'titulo' => '東京', 'poster' => null, 'fecha_estreno' => ''],
            ],
        ])->assertDontSee('clave-de-prueba');
        Http::assertSent(fn (Request $peticion) => str_starts_with($peticion->url(), 'https://api.themoviedb.org/3/'.$destino.'?')
            && $peticion['page'] === 2 && $peticion['language'] === 'es-ES' && $peticion['api_key'] === 'clave-de-prueba'
            && ($destino !== 'search/multi' || $peticion['query'] === 'El niño 東京'));
        Http::assertSentCount(1);
    }

    public static function rutas(): array
    {
        return [['/catalogo/tendencias', 'trending/all/day'], ['/catalogo/buscar?consulta=El%20ni%C3%B1o%20%E6%9D%B1%E4%BA%AC', 'search/multi']];
    }

    public function test_busca_personas_con_paginacion_independiente_y_sin_exponer_datos_extra(): void
    {
        Http::fake(['api.themoviedb.org/3/search/person?*' => Http::response([
            'page' => 2, 'total_pages' => 3, 'total_results' => 30,
            'results' => [['id' => 525, 'name' => 'Christopher Nolan', 'profile_path' => '/nolan.jpg', 'known_for_department' => 'Directing', 'known_for' => ['ignorado']],
                ['id' => 7, 'name' => 'Otra persona']],
        ])]);

        $this->getJson('/catalogo/buscar/personas?consulta=Nolan&pagina=2')->assertOk()->assertExactJson([
            'pagina' => 2, 'total_paginas' => 3, 'total_resultados' => 30,
            'resultados' => [['id' => 525, 'tipo' => 'persona', 'nombre' => 'Christopher Nolan', 'foto' => '/nolan.jpg', 'oficio' => 'Dirección'],
                ['id' => 7, 'tipo' => 'persona', 'nombre' => 'Otra persona', 'foto' => null, 'oficio' => null]],
        ])->assertDontSee('clave-de-prueba');
        Http::assertSent(fn (Request $peticion) => $peticion['query'] === 'Nolan' && $peticion['page'] === 2 && $peticion['language'] === 'es-ES');
        Http::assertSentCount(1);
    }

    public function test_busqueda_de_personas_valida_entrada_y_respuesta(): void
    {
        Http::fake(['*' => Http::response(['page' => 1, 'total_pages' => 1, 'total_results' => 1, 'results' => [['id' => 525]]])]);
        $this->getJson('/catalogo/buscar/personas?consulta[]=Nolan')->assertUnprocessable();
        Http::assertNothingSent();
        $this->getJson('/catalogo/buscar/personas?consulta=Nolan')->assertStatus(502);
    }

    #[DataProvider('rutas')]
    public function test_pagina_por_defecto_y_campos_ausentes(string $ruta, string $destino): void
    {
        Http::fake(['*' => Http::response(['page' => 1, 'total_pages' => 1, 'total_results' => 1, 'results' => [['media_type' => 'tv', 'id' => 4, 'name' => 'Serie']]])]);
        $this->getJson($ruta)->assertOk()->assertExactJson(['pagina' => 1, 'total_paginas' => 1, 'total_resultados' => 1, 'resultados' => [['id' => 4, 'tipo' => 'serie', 'titulo' => 'Serie', 'poster' => null, 'fecha_estreno' => null]]]);
        Http::assertSent(fn (Request $peticion) => $peticion['page'] === 1);
    }

    #[DataProvider('entradasInvalidas')]
    public function test_rechaza_entradas_invalidas_sin_contactar_tmdb(string $ruta): void
    {
        Http::fake();
        $this->getJson($ruta)->assertStatus(422)->assertExactJson(['error' => 'Los parámetros de consulta no son válidos.']);
        Http::assertNothingSent();
    }

    public static function entradasInvalidas(): array
    {
        return array_map(fn ($ruta) => [$ruta], [
            '/catalogo/tendencias?pagina=0', '/catalogo/tendencias?pagina=501', '/catalogo/tendencias?pagina=1.5',
            '/catalogo/tendencias?pagina[]=1', '/catalogo/tendencias?pagina=', '/catalogo/tendencias?pagina=999999999999999999999999',
            '/catalogo/buscar', '/catalogo/buscar?consulta=', '/catalogo/buscar?consulta=%20%20',
            '/catalogo/buscar?consulta[]=hola', '/catalogo/buscar?consulta='.str_repeat('a', 256), '/catalogo/buscar?consulta=hola&pagina=0',
        ]);
    }

    #[DataProvider('rutas')]
    public function test_clave_ausente_y_errores_de_conexion(string $ruta, string $destino): void
    {
        Http::fake();
        config(['services.tmdb.key' => ' ']);
        $this->getJson($ruta)->assertStatus(503)->assertExactJson(['error' => 'El catálogo no está configurado.']);
        Http::assertNothingSent();
        config(['services.tmdb.key' => 'clave-de-prueba']);
        Http::fake(['*' => Http::failedConnection('clave-de-prueba')]);
        $this->getJson($ruta)->assertStatus(502)->assertExactJson(['error' => 'El catálogo no está disponible temporalmente.']);
    }

    #[DataProvider('respuestasInvalidas')]
    public function test_rechaza_respuestas_invalidas(mixed $cuerpo, int $estado): void
    {
        Http::fake(['*' => Http::response($cuerpo, $estado)]);
        foreach (['/catalogo/tendencias', '/catalogo/buscar?consulta=hola'] as $ruta) {
            $this->getJson($ruta)->assertStatus(502)->assertExactJson(['error' => 'El catálogo no está disponible temporalmente.'])->assertDontSee('clave-de-prueba');
        }
    }

    public static function respuestasInvalidas(): array
    {
        $base = ['page' => 1, 'total_pages' => 1, 'total_results' => 1, 'results' => []];

        return [
            [['status_message' => 'clave-de-prueba'], 401], [['error' => 'clave-de-prueba'], 500], ['no json', 200],
            ['{"page":1,"total_pages":0,"total_results":0,"results":{}}', 200],
            [array_replace($base, ['page' => 2]), 200], [array_replace($base, ['total_pages' => -1]), 200],
            [array_replace($base, ['total_results' => '1']), 200], [array_replace($base, ['results' => 'mal']), 200],
            [array_replace($base, ['results' => [['media_type' => 'desconocido']]]), 200],
            [array_replace($base, ['results' => [['media_type' => 'movie', 'id' => 1]]]), 200],
            [array_replace($base, ['results' => [['media_type' => 'tv', 'id' => 1, 'name' => 'Serie', 'poster_path' => 42]]]), 200],
            [array_replace($base, ['results' => [['media_type' => 'movie', 'id' => 1, 'title' => 'Película', 'release_date' => []]]]), 200],
        ];
    }

    #[DataProvider('rutas')]
    public function test_una_pagina_de_personas_puede_quedar_vacia(string $ruta, string $destino): void
    {
        Http::fake(['*' => Http::response([
            'page' => 500, 'total_pages' => 600, 'total_results' => 1,
            'results' => [['media_type' => 'person', 'name' => 'Persona']],
        ])]);

        $this->getJson($ruta.(str_contains($ruta, '?') ? '&' : '?').'pagina=500')
            ->assertOk()->assertExactJson(['pagina' => 500, 'total_paginas' => 600, 'total_resultados' => 1, 'resultados' => []]);
    }
}
