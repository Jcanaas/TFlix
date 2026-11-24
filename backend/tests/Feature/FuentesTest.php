<?php

namespace Tests\Feature;

use App\Servicios\BuscadorTorrents;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class FuentesTest extends TestCase
{
    private const HASH_A = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';

    protected function setUp(): void
    {
        parent::setUp();
        config(['session.driver' => 'array', 'services.tmdb.key' => 'tmdb-test']);
        $this->buscador([]);
        Http::preventStrayRequests();
    }

    private function buscador(array $resultado): void
    {
        $buscador = \Mockery::mock(BuscadorTorrents::class);
        $buscador->shouldReceive('buscar')->byDefault()->andReturn($resultado);
        $this->app->instance(BuscadorTorrents::class, $buscador);
    }

    private function stream(string $hash, string $titulo, string $proveedor, int $fileIdx = 0, ?int $size = null): array
    {
        return [
            'infoHash' => $hash, 'fileIdx' => $fileIdx, 'name' => 'Torrentio',
            'title' => "$proveedor\n👤 8 💾 1.5 GB 🇪🇸 Castellano 1080p $titulo",
            'behaviorHints' => $size === null ? [] : ['videoSize' => $size],
        ];
    }

    public function test_busca_id_imdb_en_tmdb_y_consulta_proveedores_filtrados_de_torrentio(): void
    {
        $hashB = str_repeat('b', 40);
        $hashC = str_repeat('c', 40);
        $fuenteA = $this->stream(self::HASH_A, 'recurso A', 'mejortorrent', 2, 1500);
        $fuenteA['title'] = 'mejortorrent · 👤 2 · 💾 1.5 GB · Castellano 1080p recurso A';
        $fuenteB = $this->stream($hashB, 'recurso B', 'yts', 0, 2500);
        $fuenteB['title'] = 'yts · 👤 4 · 💾 2.5 GB · 1080p recurso B';
        $fuenteC = $this->stream($hashC, 'recurso C', 'wolfmax4k', 1, 3500);
        $fuenteC['title'] = "Release 1\n⚙️ wolfmax4k\n👤 5 · 💾 3.5 GB · 🇪🇸 Castellano 1080p recurso C";
        Http::fake([
            'api.themoviedb.org/*' => Http::response(['id' => 42, 'imdb_id' => 'tt0133093']),
            'torrentio.strem.fun/*' => Http::response(['streams' => [$fuenteA, $fuenteB, $fuenteC]]),
        ]);

        $respuesta = $this->getJson('/catalogo/fuentes?tipo=pelicula&id=42&nombre=Origen%20traducido');
        $respuesta->assertOk()->assertJsonCount(3, 'fuentes')
            ->assertJsonPath('proveedores.0.nombre', 'Torrentio')
            ->assertJsonPath('proveedores.0.estado', 'ok')
            ->assertJsonPath('fuentes.0.proveedor', 'wolfmax4k')
            ->assertJsonPath('fuentes.0.idioma', 'castellano')
            ->assertJsonPath('fuentes.0.semillas', 5)
            ->assertJsonPath('fuentes.0.tamano', 3500)
            ->assertJsonPath('fuentes.0.calidad', '1080p');
        $this->assertStringNotContainsString(self::HASH_A, $respuesta->getContent());
        Http::assertSent(fn (Request $peticion) => str_starts_with($peticion->url(), 'https://api.themoviedb.org/3/movie/42/external_ids?') && $peticion['api_key'] === 'tmdb-test');
        Http::assertNotSent(fn (Request $peticion) => str_contains($peticion->url(), 'cinemeta'));
        Http::assertSent(fn (Request $peticion) => str_starts_with($peticion->url(), 'https://torrentio.strem.fun/providers=')
            && str_contains($peticion->url(), 'mejortorrent,wolfmax4k,cinecalidad,elitetorrent,yts,eztv,thepiratebay,1337x,torrentgalaxy,magnetdl,besttorrents%7Clanguage=spanish/stream/movie/tt0133093.json'));
        Http::assertSentCount(2);
    }

    public function test_serie_con_titulo_en_espanol_usa_el_id_de_imdb_de_tmdb(): void
    {
        Http::fake([
            'api.themoviedb.org/*' => Http::response(['id' => 5920, 'imdb_id' => 'tt1196946']),
            'torrentio.strem.fun/*' => Http::response(['streams' => [$this->stream(self::HASH_A, 'S01E01', 'eztv')]]),
        ]);
        $this->getJson('/catalogo/fuentes?tipo=serie&id=5920&nombre=El%20mentalista&temporada=1&episodio=1')
            ->assertOk()->assertJsonPath('proveedores.0.estado', 'ok')->assertJsonCount(1, 'fuentes');
        Http::assertSent(fn (Request $peticion) => str_starts_with($peticion->url(), 'https://api.themoviedb.org/3/tv/5920/external_ids?'));
        Http::assertSent(fn (Request $peticion) => str_ends_with($peticion->url(), '/stream/series/tt1196946:1:1.json'));
    }

    #[DataProvider('titulosConSemillas')]
    public function test_distingue_semillas_de_otros_numeros(string $titulo, ?int $semillas): void
    {
        $fuente = $this->stream(self::HASH_A, 'Recurso', 'yts');
        $fuente['title'] = $titulo;
        Http::fake([
            'api.themoviedb.org/*' => Http::response(['id' => 42, 'imdb_id' => 'tt0133093']),
            'torrentio.strem.fun/*' => Http::response(['streams' => [$fuente]]),
        ]);

        $this->getJson('/catalogo/fuentes?tipo=pelicula&id=42&nombre=Recurso')->assertOk()
            ->assertJsonCount(1, 'fuentes')->assertJsonPath('fuentes.0.semillas', $semillas);
    }

    public static function titulosConSemillas(): array
    {
        return [
            'cero conocido' => ["Recurso 1080p\n👤 0 💾 1.5 GB ⚙️ yts", 0],
            'pocas' => ["Recurso 1080p\n👤 4 💾 1.5 GB ⚙️ yts", 4],
            'miles' => ["Recurso 1080p\nSeeders: 1,234 💾 1.5 GB ⚙️ yts", 1234],
            'sin dato' => ["Recurso 1080p S01E02\n💾 1.5 GB ⚙️ yts", null],
        ];
    }

    public function test_si_tmdb_no_da_id_de_imdb_se_busca_por_nombre_en_cinemeta(): void
    {
        Http::fake([
            'api.themoviedb.org/*' => Http::response(['id' => 42, 'imdb_id' => null]),
            'v3-cinemeta.strem.io/*' => Http::response(['metas' => [['id' => 'tt0133093', 'type' => 'movie', 'name' => 'Matrix']]]),
            'torrentio.strem.fun/*' => Http::response(['streams' => []]),
        ]);
        $this->getJson('/catalogo/fuentes?tipo=pelicula&id=42&nombre=Matrix')->assertOk()->assertJsonPath('proveedores.0.estado', 'ok');
        Http::assertSent(fn (Request $peticion) => str_ends_with($peticion->url(), '/stream/movie/tt0133093.json'));
    }

    public function test_castellano_va_primero_seguro_antes_que_probable_y_latino_despues(): void
    {
        $multi = $this->stream(str_repeat('d', 40), 'Peli 1080p multi', 'thepiratebay');
        $multi['title'] = "Peli 1080p EN/ES/FR\n👤 90 💾 2 GB ⚙️ ThePirateBay\n🇬🇧 / 🇪🇸";
        $latino = $this->stream(str_repeat('e', 40), 'Peli 1080p', '1337x');
        $latino['title'] = "Peli 1080p Latino\n👤 200 💾 2 GB ⚙️ 1337x\n🇲🇽";
        $ingles = $this->stream(str_repeat('f', 40), 'Peli 1080p', 'yts');
        $ingles['title'] = "Peli 1080p WEB\n👤 500 💾 2 GB ⚙️ YTS";
        $seguro = $this->stream(str_repeat('a', 40), 'Peli', 'wolfmax4k');
        $seguro['title'] = "Peli [Castellano]\n👤 4 💾 2 GB ⚙️ Wolfmax4k";
        Http::fake([
            'api.themoviedb.org/*' => Http::response(['id' => 7, 'imdb_id' => 'tt1234567']),
            'torrentio.strem.fun/*' => Http::response(['streams' => [$ingles, $latino, $multi, $seguro]]),
        ]);

        $r = $this->getJson('/catalogo/fuentes?tipo=pelicula&id=7&nombre=Peli')->assertOk();
        $this->assertSame(['castellano', 'castellano', 'latino', 'desconocido'], array_column($r->json('fuentes'), 'idioma'));
        $this->assertSame('wolfmax4k', strtolower($r->json('fuentes.0.proveedor')));   // seguro, aunque tenga menos semillas
        $this->assertArrayNotHasKey('castellano_seguro', $r->json('fuentes.0'));
    }

    public function test_cinecalidad_y_dual_lat_son_latino_no_castellano(): void
    {
        $cine = $this->stream(str_repeat('a', 40), 'Origen.2010.1080p-Dual-Lat', 'cinecalidad');
        $cine['title'] = "Origen.2010.1080p-Dual-Lat\n👤 9 💾 2 GB ⚙️ Cinecalidad";
        $elite = $this->stream(str_repeat('b', 40), 'Origen 1080p', 'elitetorrent');
        $elite['title'] = "Origen 1080p\n👤 4 💾 2 GB ⚙️ EliteTorrent";
        Http::fake([
            'api.themoviedb.org/*' => Http::response(['id' => 7, 'imdb_id' => 'tt1234567']),
            'torrentio.strem.fun/*' => Http::response(['streams' => [$cine, $elite]]),
        ]);

        $r = $this->getJson('/catalogo/fuentes?tipo=pelicula&id=7&nombre=Origen')->assertOk();
        $this->assertSame(['castellano', 'latino'], array_column($r->json('fuentes'), 'idioma'));
        $this->assertSame('EliteTorrent', $r->json('fuentes.0.proveedor'));
    }

    public function test_las_fuentes_devueltas_se_pueden_reproducir_aunque_torrentio_traiga_cientos(): void
    {
        $streams = [];
        for ($i = 1; $i <= 300; $i++) {
            $fuente = $this->stream(sprintf('%040x', $i), "Peli $i", 'yts');
            $fuente['title'] = "Peli $i Castellano\n👤 ".(1000 - $i).' 💾 1 GB ⚙️ YTS';
            $streams[] = $fuente;
        }
        Http::fake([
            'api.themoviedb.org/*' => Http::response(['id' => 7, 'imdb_id' => 'tt1234567']),
            'torrentio.strem.fun/*' => Http::response(['streams' => array_slice($streams, 0, 300)]),
        ]);

        $respuesta = $this->getJson('/catalogo/fuentes?tipo=pelicula&id=7&nombre=Peli')->assertOk()->assertJsonCount(15, 'fuentes');
        $guardadas = session('fuentes_reproduccion');
        $this->assertCount(15, $guardadas);
        foreach ($respuesta->json('fuentes') as $fuente) {
            $this->assertArrayHasKey($fuente['referencia'], $guardadas);
        }
    }

    public function test_anime_pone_primero_las_fuentes_que_empiezan_por_el_titulo_sin_descartar_el_resto(): void
    {
        $r = fn (string $hash, string $titulo, int $semillas) => ['infoHash' => str_repeat($hash, 40), 'fileIdx' => 0, 'name' => 'Torrentio',
            'title' => "$titulo\n👤 $semillas 💾 1 GB ⚙️ Nyaa"];
        Http::fake(['torrentio.strem.fun/*' => Http::response(['streams' => [
            $r('a', 'JoJos Bizarre Adventure S06E09 Frightening Monsters Part 1', 2725),
            $r('b', '[NanakoRaws] Pocket Monsters (2023) - 157', 490),
            $r('c', '[Erai-raws] Shingeki no Kyojin - 01', 300),
            $r('d', '[MuGi] Re:Monster Season 1 (BD 1080p)', 21),
            $r('e', '[Grupo] Monster (2004) - 01 [1080p]', 30),
            $r('f', 'Monster S01 MULTi 1080p', 12),
        ]])]);

        $nombres = array_column($this->getJson('/catalogo/fuentes?tipo=anime&id=10&nombre=Monster&temporada=1&episodio=1')->assertOk()->json('fuentes'), 'nombre');
        $this->assertSame(['[Grupo] Monster (2004) - 01 [1080p]', 'Monster S01 MULTi 1080p'], array_slice($nombres, 0, 2));   // empiezan por el título
        $this->assertSame('[MuGi] Re:Monster Season 1 (BD 1080p)', $nombres[2]);                                              // lo contienen
        $this->assertCount(6, $nombres);                                                                                      // nada se descarta
        $this->assertContains('[Erai-raws] Shingeki no Kyojin - 01', $nombres);
    }

    public function test_peliculas_y_series_no_se_reordenan_por_nombre_porque_el_titulo_puede_ir_traducido(): void
    {
        $ingles = $this->stream(str_repeat('a', 40), 'x', 'yts');
        $ingles['title'] = "Inception 2010 1080p\n👤 50 💾 2 GB ⚙️ YTS";
        Http::fake([
            'api.themoviedb.org/*' => Http::response(['id' => 27205, 'imdb_id' => 'tt1375666']),
            'torrentio.strem.fun/*' => Http::response(['streams' => [$ingles]]),
        ]);
        $this->getJson('/catalogo/fuentes?tipo=pelicula&id=27205&nombre=Origen')->assertOk()->assertJsonCount(1, 'fuentes');
    }

    public function test_anime_usa_cinemeta_id_de_imdb_y_consulta_sin_filtro_providers(): void
    {
        $episodio = $this->stream(str_repeat('d', 40), 'episodio', 'nyaa', 4);
        $episodio['title'] = "[Grupo] Anime - 02 (1080p)\n👤 8 💾 1.5 GB 🇪🇸 Castellano ⚙️ nyaa";
        Http::fake(['torrentio.strem.fun/*' => Http::response(['streams' => [$episodio]])]);

        $this->getJson('/catalogo/fuentes?tipo=anime&id=12345678&nombre=Anime&temporada=1&episodio=2')
            ->assertOk()->assertJsonPath('fuentes.0.proveedor', 'nyaa')
            ->assertJsonPath('fuentes.0.idioma', 'castellano');
        Http::assertSent(fn (Request $peticion) => $peticion->url() === 'https://torrentio.strem.fun/stream/series/kitsu:12345678:2.json');
        Http::assertSentCount(1);
    }

    public function test_no_encontrar_id_imdb_evitar_consultar_torrentio(): void
    {
        Http::fake(['api.themoviedb.org/*' => Http::response([], 404), 'v3-cinemeta.strem.io/*' => Http::response(['metas' => [['id' => 'tt9876543', 'type' => 'series', 'name' => 'Otro']]])]);
        $this->getJson('/catalogo/fuentes?tipo=serie&id=42&nombre=Serie&temporada=1&episodio=2')
            ->assertOk()->assertJsonPath('fuentes', [])->assertJsonPath('proveedores.0.estado', 'sin_id_imdb');
        Http::assertSentCount(2);   // TMDB sin ID y Cinemeta sin coincidencia: Torrentio no se consulta
    }

    public function test_sin_clave_tmdb_sigue_permitiendo_buscar_anime(): void
    {
        Http::fake(['torrentio.strem.fun/*' => Http::response(['streams' => []])]);
        $this->getJson('/catalogo/fuentes?tipo=anime&id=12345678&nombre=Anime&temporada=0&episodio=0')
            ->assertOk()->assertJsonPath('proveedores.0.estado', 'ok');
        Http::assertSentCount(1);
    }

    #[DataProvider('consultasInvalidas')]
    public function test_rechaza_parametros_invalidos_antes_de_consultar(string $consulta): void
    {
        Http::fake();
        $this->getJson('/catalogo/fuentes?'.$consulta)->assertStatus(422);
        Http::assertNothingSent();
    }

    public static function consultasInvalidas(): array
    {
        return array_map(fn ($consulta) => [$consulta], [
            '', 'tipo=otro&id=1&nombre=X', 'tipo=pelicula&id=0&nombre=X', 'tipo=anime&id=0&nombre=X&temporada=1&episodio=1',
            'tipo=anime&id=tt123&nombre=X&temporada=1&episodio=1', 'tipo=pelicula&id=1&nombre=%20',
            'tipo=pelicula&id=1&nombre=X&temporada=0', 'tipo=serie&id=1&nombre=X',
            'tipo=serie&id=1&nombre=X&temporada=0&episodio=-1', 'tipo=serie&id=1&nombre=X&episodio=0',
            'tipo=pelicula&id=1&nombre=X&pagina=2',
        ]);
    }

    public function test_limita_a_quince_y_no_repite_la_misma_fuente(): void
    {
        $streams = [];
        for ($i = 0; $i < 20; $i++) {
            $hash = str_pad(dechex($i + 1), 40, '0', STR_PAD_LEFT);
            $streams[] = $this->stream($hash, "fuente $i", 'yts', 0, $i);
        }
        $streams[] = $streams[0];
        Http::fake([
            'api.themoviedb.org/*' => Http::response([], 404),
            'v3-cinemeta.strem.io/*' => Http::response(['metas' => [['id' => 'tt12345678', 'type' => 'movie', 'name' => 'Película']]]),
            'torrentio.strem.fun/*' => Http::response(['streams' => $streams]),
        ]);
        $respuesta = $this->getJson('/catalogo/fuentes?tipo=pelicula&id=42&nombre=Película')->assertOk();
        $this->assertCount(15, $respuesta->json('fuentes'));
        $this->assertSame(15, count(array_unique(array_column($respuesta->json('fuentes'), 'referencia'))));
    }

    public function test_combina_fuentes_scrapeadas_y_torrentio_sin_enviar_el_magnet_al_navegador(): void
    {
        $hash = str_repeat('e', 40);
        $this->buscador([[
            'info_hash' => $hash, 'file_index' => null, 'proveedor' => 'yts', 'nombre' => 'Película Castellano 1080p',
            'idioma' => 'castellano', 'calidad' => '1080p', 'tamano' => 5000, 'semillas' => 9,
        ]]);
        Http::fake([
            'api.themoviedb.org/*' => Http::response([], 404),
            'v3-cinemeta.strem.io/*' => Http::response(['metas' => [['id' => 'tt12345678', 'type' => 'movie', 'name' => 'Matrix']]]),
            'torrentio.strem.fun/*' => Http::response(['streams' => []]),
        ]);

        $respuesta = $this->getJson('/catalogo/fuentes?tipo=pelicula&id=42&nombre=Matrix')->assertOk();
        $respuesta->assertJsonPath('fuentes.0.proveedor', 'yts')->assertJsonMissingPath('fuentes.0.info_hash');
        $this->assertStringNotContainsString($hash, $respuesta->getContent());
    }

    public function test_avisa_si_node_no_esta_instalado_para_las_fuentes_adicionales(): void
    {
        $this->app->forgetInstance(BuscadorTorrents::class);
        config(['services.node.binary' => 'binario-node-inexistente-tflix']);
        Http::fake([
            'api.themoviedb.org/*' => Http::response([], 404),
            'v3-cinemeta.strem.io/*' => Http::response(['metas' => [['id' => 'tt12345678', 'type' => 'movie', 'name' => 'Matrix']]]),
            'torrentio.strem.fun/*' => Http::response(['streams' => []]),
        ]);
        $this->getJson('/catalogo/fuentes?tipo=pelicula&id=42&nombre=Matrix')
            ->assertOk()->assertJsonPath('proveedores.1.estado', 'node_requerido');
    }

    public function test_packs_quedan_al_final_y_no_fijan_un_file_index_ambiguo(): void
    {
        $hashPack = str_repeat('f', 40);
        $pack = $this->stream($hashPack, 'Pack', 'eztv', 7, 2000);
        $pack['title'] = "Serie Complete Series\n⚙️ eztv\n👤 50 · 1080p";
        Http::fake([
            'api.themoviedb.org/*' => Http::response([], 404),
            'v3-cinemeta.strem.io/*' => Http::response(['metas' => [['id' => 'tt12345678', 'type' => 'series', 'name' => 'Serie']]]),
            'torrentio.strem.fun/*' => Http::response(['streams' => [
                $pack,
                $this->stream(str_repeat('1', 40), 'Episodio suelto', 'eztv', 2, 1000),
            ]]),
        ]);
        $this->getJson('/catalogo/fuentes?tipo=serie&id=42&nombre=Serie&temporada=1&episodio=2')
            ->assertOk()->assertJsonPath('fuentes.0.pack', false)->assertJsonPath('fuentes.1.pack', true);
        $fuentes = $this->app['session.store']->get('fuentes_reproduccion');
        $this->assertNull($fuentes[array_key_first(array_filter($fuentes, fn ($item) => $item['info_hash'] === $hashPack))]['file_index']);
    }
}
