<?php

namespace Tests\Feature;

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class BsoTest extends TestCase
{
    private function albumes(): array
    {
        return ['resultCount' => 3, 'results' => [
            ['collectionId' => 11, 'collectionName' => 'Dune: Part Two (Original Motion Picture Soundtrack)', 'artistName' => 'Hans Zimmer', 'primaryGenreName' => 'Banda sonora',
                'releaseDate' => '2024-02-23T08:00:00Z', 'trackCount' => 25, 'collectionViewUrl' => 'https://music.apple.com/es/album/dune-part-two/11?uo=4', 'artworkUrl100' => 'https://is1-ssl.mzstatic.com/image/thumb/x/100x100bb.jpg'],
            ['collectionId' => 12, 'collectionName' => 'Dune', 'artistName' => 'Toto', 'primaryGenreName' => 'Pop', 'trackCount' => 17, 'artworkUrl100' => 'https://is1-ssl.mzstatic.com/a/100x100bb.jpg'],
            ['collectionId' => 13, 'collectionName' => 'Dune OST sin portada válida', 'artistName' => 'X', 'primaryGenreName' => 'Pop', 'artworkUrl100' => 'https://evil.example.com/100x100bb.jpg'],
        ]];
    }

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
    }

    public function test_buscar_devuelve_solo_bandas_sonoras_con_portada_grande(): void
    {
        Http::fake(['itunes.apple.com/*' => Http::response($this->albumes())]);

        $r = $this->getJson('/catalogo/bso?q=Dune')->assertOk();

        $this->assertSame([11, 13], array_column($r->json('albumes'), 'id'));
        $this->assertSame('https://is1-ssl.mzstatic.com/image/thumb/x/600x600bb.jpg', $r->json('albumes.0.portada'));
        $this->assertSame('2024', $r->json('albumes.0.anio'));
        $this->assertSame('https://music.apple.com/es/album/dune-part-two/11', $r->json('albumes.0.enlace'));
        $this->assertSame('https://embed.music.apple.com/es/album/dune-part-two/11', $r->json('albumes.0.incrustado'));
        $this->assertNull($r->json('albumes.1.enlace'), 'sin enlace de Apple no se inventa uno');
        $this->assertNull($r->json('albumes.1.portada'), 'una imagen que no es de Apple no se acepta');
        Http::assertSent(fn (Request $p) => $p['term'] === 'Dune soundtrack' && $p['entity'] === 'album');
    }

    public function test_buscar_valida_la_consulta_y_no_llama_al_servicio(): void
    {
        Http::fake();

        $this->getJson('/catalogo/bso?q=a')->assertStatus(422);
        $this->getJson('/catalogo/bso')->assertStatus(422);
        $this->getJson('/catalogo/bso?q='.str_repeat('x', 101))->assertStatus(422);
        Http::assertNothingSent();
    }

    public function test_buscar_cachea_la_respuesta(): void
    {
        Http::fake(['itunes.apple.com/*' => Http::response($this->albumes())]);

        $this->getJson('/catalogo/bso?q=Dune')->assertOk();
        $this->getJson('/catalogo/bso?q=dune')->assertOk();

        Http::assertSentCount(1);
    }

    public function test_si_el_servicio_falla_responde_502_con_mensaje_claro(): void
    {
        Http::fake(['itunes.apple.com/*' => Http::response('', 500)]);

        $this->getJson('/catalogo/bso?q=Dune')->assertStatus(502)->assertJsonPath('error', fn ($m) => str_contains($m, 'música'));
    }

    public function test_si_un_album_nombra_todas_las_palabras_del_titulo_solo_salen_esos(): void
    {
        Http::fake(['itunes.apple.com/*' => Http::response(['results' => [
            ['collectionId' => 1, 'collectionName' => 'The Lion King (Original Motion Picture Soundtrack)', 'artistName' => 'Hans Zimmer', 'primaryGenreName' => 'Banda sonora'],
            ['collectionId' => 2, 'collectionName' => 'Dune: Part Two (Original Motion Picture Soundtrack)', 'artistName' => 'Hans Zimmer', 'primaryGenreName' => 'Banda sonora'],
        ]])]);

        $this->getJson('/catalogo/bso?q=Dune Part Two')->assertOk()->assertJsonCount(1, 'albumes')->assertJsonPath('albumes.0.id', 2);
    }

    public function test_si_ningun_album_coincide_con_el_titulo_se_devuelven_los_de_la_busqueda(): void
    {
        Http::fake(['itunes.apple.com/*' => Http::response(['results' => [
            ['collectionId' => 5, 'collectionName' => 'The Lord of the Rings (Original Motion Picture Soundtrack)', 'artistName' => 'Howard Shore', 'primaryGenreName' => 'Banda sonora'],
        ]])]);

        $this->getJson('/catalogo/bso?q=El señor de los anillos')->assertOk()->assertJsonCount(1, 'albumes');
    }

    private function video(string $id, string $titulo, string $canal, string $duracion, bool $incrustable = true): array
    {
        return ['id' => $id, 'snippet' => ['title' => $titulo, 'channelTitle' => $canal], 'contentDetails' => ['duration' => $duracion], 'status' => ['embeddable' => $incrustable]];
    }

    private function fakeYoutube(array $videos): void
    {
        Http::fake([
            'www.googleapis.com/youtube/v3/search*' => Http::response(['items' => array_map(fn (array $v): array => ['id' => ['videoId' => $v['id']]], $videos)]),
            'www.googleapis.com/youtube/v3/videos*' => Http::response(['items' => $videos]),
        ]);
    }

    private function pista(array $extra = []): string
    {
        return '/catalogo/bso/pista?'.http_build_query($extra + ['nombre' => 'Eclipse', 'artista' => 'Hans Zimmer', 'album' => 'Dune: Part Two', 'duracion_ms' => 313952]);
    }

    public function test_pista_elige_el_audio_oficial_con_la_misma_duracion_y_no_expone_la_clave(): void
    {
        config(['services.youtube.key' => 'clave-secreta-de-prueba']);
        $this->fakeYoutube([
            $this->video('remix00001', 'Eclipse (Remix) - Hans Zimmer', 'DJ X', 'PT5M14S'),
            $this->video('largo00001', 'Eclipse - Hans Zimmer (extended)', 'Otro', 'PT9M1S'),
            $this->video('bueno00001', 'Dune: Part Two Soundtrack | Eclipse - Hans Zimmer | WaterTower', 'WaterTower Music', 'PT5M13S'),
        ]);

        $r = $this->getJson($this->pista())->assertOk()->assertJsonPath('id', 'bueno00001');

        $this->assertStringNotContainsString('clave-secreta-de-prueba', $r->getContent());
        Http::assertSent(fn (Request $p) => str_contains($p->url(), '/search') && $p->hasHeader('x-goog-api-key', 'clave-secreta-de-prueba') && ! str_contains($p->url(), 'clave-secreta-de-prueba') && $p['videoEmbeddable'] === 'true');
    }

    public function test_pista_prefiere_el_canal_topic_del_artista(): void
    {
        config(['services.youtube.key' => 'k']);
        $this->fakeYoutube([
            $this->video('fan0000001', 'Eclipse - Hans Zimmer', 'Un fan', 'PT5M14S'),
            $this->video('topic00001', 'Eclipse', 'Hans Zimmer - Topic', 'PT5M14S'),
        ]);

        $this->getJson($this->pista())->assertOk()->assertJsonPath('id', 'topic00001')->assertJsonPath('oficial', true);
    }

    public function test_pista_rechaza_versiones_duraciones_distintas_y_videos_no_incrustables(): void
    {
        config(['services.youtube.key' => 'k']);
        $this->fakeYoutube([
            $this->video('live000001', 'Eclipse live - Hans Zimmer', 'X', 'PT5M14S'),
            $this->video('dur0000001', 'Eclipse - Hans Zimmer', 'X', 'PT7M0S'),
            $this->video('noinc00001', 'Eclipse - Hans Zimmer', 'Hans Zimmer - Topic', 'PT5M14S', false),
            $this->video('otra000001', 'Otra canción - Hans Zimmer', 'Hans Zimmer - Topic', 'PT5M14S'),
        ]);

        $this->getJson($this->pista())->assertNotFound();
        $this->getJson($this->pista())->assertNotFound();
        Http::assertSentCount(2);   // la segunda respuesta sale de la caché
    }

    public function test_pista_sin_clave_o_con_datos_invalidos_no_llama_al_servicio(): void
    {
        Http::fake();
        config(['services.youtube.key' => '']);
        $this->getJson($this->pista())->assertStatus(503);

        config(['services.youtube.key' => 'k']);
        $this->getJson('/catalogo/bso/pista?nombre=')->assertStatus(422);
        $this->getJson($this->pista(['duracion_ms' => 'abc']))->assertStatus(422);
        Http::assertNothingSent();
    }

    public function test_pista_con_cuota_agotada_responde_502(): void
    {
        config(['services.youtube.key' => 'k']);
        Http::fake(['www.googleapis.com/*' => Http::response(['error' => 'cuota'], 403)]);

        $this->getJson($this->pista())->assertStatus(502);
    }

    public function test_album_lista_las_pistas_ordenadas_con_vista_previa_valida(): void
    {
        Http::fake(['itunes.apple.com/lookup*' => Http::response(['results' => [
            ['wrapperType' => 'collection', 'collectionId' => 11, 'collectionName' => 'Dune: Part Two (Original Motion Picture Soundtrack)', 'artistName' => 'Hans Zimmer', 'trackCount' => 2],
            ['wrapperType' => 'track', 'trackNumber' => 2, 'trackName' => 'Eclipse', 'artistName' => 'Hans Zimmer', 'trackTimeMillis' => 313952, 'previewUrl' => 'https://audio-ssl.itunes.apple.com/p/2.m4a'],
            ['wrapperType' => 'track', 'trackNumber' => 1, 'trackName' => 'Beginnings', 'artistName' => 'Hans Zimmer', 'trackTimeMillis' => 536280, 'previewUrl' => 'https://malo.example.com/1.m4a'],
        ]])]);

        $r = $this->getJson('/catalogo/bso/11')->assertOk()->assertJsonPath('album.nombre', 'Dune: Part Two (Original Motion Picture Soundtrack)');

        $this->assertSame(['Beginnings', 'Eclipse'], array_column($r->json('pistas'), 'nombre'));
        $this->assertNull($r->json('pistas.0.vista_previa'), 'un audio que no es de Apple no se acepta');
        $this->assertSame('https://audio-ssl.itunes.apple.com/p/2.m4a', $r->json('pistas.1.vista_previa'));
        $this->assertSame(313952, $r->json('pistas.1.duracion_ms'));
    }

    public function test_album_inexistente_o_invalido(): void
    {
        Http::fake(['itunes.apple.com/lookup*' => Http::response(['results' => []])]);

        $this->getJson('/catalogo/bso/999')->assertNotFound();
        $this->getJson('/catalogo/bso/abc')->assertNotFound();
    }
}
