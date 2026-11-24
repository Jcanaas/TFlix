<?php

namespace Tests\Feature;

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class SubtitulosStremioTest extends TestCase
{
    private const SRT = "1\n00:00:13,000 --> 00:00:14,500\nHola <i>mundo</i>\n\n2\n00:01:02,5 --> 00:01:04,25\nAdiós\n";

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.opensubtitles' => ['key' => null, 'usuario' => null, 'password' => null], 'services.tmdb.key' => 'tmdb-test']);
        Cache::flush();
        Http::preventStrayRequests();
    }

    private function fila(string $url, string $lang, string $release, array $extra = []): array
    {
        return array_merge(['id' => '1', 'url' => $url, 'lang' => $lang, 'SubEncoding' => 'CP1252', 'movieReleaseName' => $release, 'subtitleFileName' => $release.'.srt', 'fpsMilli' => 25000], $extra);
    }

    public function test_pelicula_sin_clave_de_opensubtitles_busca_por_imdb_y_ordena_por_parecido(): void
    {
        Http::fake([
            'api.themoviedb.org/*' => Http::response(['id' => 27205, 'imdb_id' => 'tt1375666']),
            'opensubtitles-v3.strem.io/*' => Http::response(['subtitles' => [
                $this->fila('https://subs5.strem.io/a', 'spa', 'Inception.2010.CAM.XviD-MAGNET'),
                $this->fila('https://subs5.strem.io/b', 'spa', 'Inception.2010.1080p.BluRay.x264-GRUPO'),
                $this->fila('https://subs5.strem.io/c', 'eng', 'Inception.2010.1080p.BluRay.x264-GRUPO'),
                $this->fila('https://subs5.strem.io/d', 'spl', 'Inception 2010 Latino'),
                $this->fila('https://evil.example.com/e', 'spa', 'Inception.2010.1080p.BluRay.x264-GRUPO'),
                $this->fila('http://subs5.strem.io/f', 'spa', 'Inception.2010.1080p.BluRay.x264-GRUPO'),
                ['url' => 'https://subs5.strem.io/g', 'lang' => 'spa'],
            ]]),
        ]);

        $r = $this->getJson('/catalogo/subtitulos?tipo=pelicula&id=27205&nombre=Origen&release='.urlencode('Inception.2010.1080p.BluRay.x264-GRUPO'))->assertOk();
        $filas = $r->json('subtitulos');
        $this->assertSame(['Inception.2010.1080p.BluRay.x264-GRUPO', 'Inception.2010.CAM.XviD-MAGNET', 'Sin nombre', 'Inception 2010 Latino'], array_column($filas, 'release'));
        $this->assertSame(['stremio', 'stremio', 'stremio', 'stremio'], array_column($filas, 'fuente'));
        $this->assertSame('latino', $filas[3]['idioma']);
        $this->assertMatchesRegularExpression('/\As[0-9a-f]{16}\z/', $filas[0]['id']);
        $this->assertStringNotContainsString('subs5', $r->getContent());   // el navegador no recibe URLs, solo códigos opacos
        Http::assertSent(fn (Request $p) => $p->url() === 'https://opensubtitles-v3.strem.io/subtitles/movie/tt1375666.json');
        $this->assertCount(0, Http::recorded(fn (Request $p) => str_contains($p->url(), 'api.opensubtitles.com')));   // sin clave no se llama a OpenSubtitles
    }

    public function test_serie_usa_imdb_temporada_y_episodio_y_anime_usa_el_id_de_kitsu(): void
    {
        Http::fake([
            'api.themoviedb.org/*' => Http::response(['id' => 5920, 'imdb_id' => 'tt1196946']),
            'opensubtitles-v3.strem.io/*' => Http::response(['subtitles' => []]),
            'anime-kitsu.strem.fun/*' => Http::response(['subtitles' => [$this->fila('https://subs5.strem.io/k', 'spa', 'Monster 01')]]),
        ]);
        $this->getJson('/catalogo/subtitulos?tipo=serie&id=5920&nombre=El%20mentalista&temporada=2&episodio=3')->assertOk()->assertJsonPath('subtitulos', []);
        Http::assertSent(fn (Request $p) => $p->url() === 'https://opensubtitles-v3.strem.io/subtitles/series/tt1196946:2:3.json');

        $r = $this->getJson('/catalogo/subtitulos?tipo=anime&id=10&nombre=Monster&episodio=1&anio=2004')->assertOk();
        $this->assertSame(['Monster 01'], array_column($r->json('subtitulos'), 'release'));
        Http::assertSent(fn (Request $p) => $p->url() === 'https://anime-kitsu.strem.fun/subtitles/series/kitsu:10:1.json');
    }

    public function test_serie_descarta_los_de_otro_episodio_y_marca_como_seguros_los_que_llevan_el_pedido(): void
    {
        Http::fake([
            'api.themoviedb.org/*' => Http::response(['imdb_id' => 'tt1196946']),
            'opensubtitles-v3.strem.io/*' => Http::response(['subtitles' => [
                $this->fila('https://subs5.strem.io/1', 'spa', 'The.Mentalist.S03E19.HDTV.XviD-2HD'),          // mal etiquetado: es otro episodio
                $this->fila('https://subs5.strem.io/2', 'spa', 'The Mentalist - 1x01 - Pilot.HDTV.0TV'),         // 1x01: seguro
                $this->fila('https://subs5.strem.io/3', 'spa', 'The Mentalist'),                                  // sin marca: no se descarta, pero no es seguro
                $this->fila('https://subs5.strem.io/4', 'spa', 'The.Mentalist.S01E02.720p'),                     // otro episodio de la misma temporada
                $this->fila('https://subs5.strem.io/5', 'spa', 'The.Mentalist.S01E01.Pilot.720p.HDTV.x264-CTU'), // S01E01: seguro
                $this->fila('https://subs5.strem.io/6', 'spa', 'The.Mentalist.S1E10.720p'),                       // E10 no es E1
            ]]),
        ]);

        $r = $this->getJson('/catalogo/subtitulos?tipo=serie&id=5920&nombre=x&temporada=1&episodio=1&release='.urlencode('The.Mentalist.S01E01.Pilot.720p.HDTV.x264-CTU'))->assertOk();
        $this->assertSame(['The.Mentalist.S01E01.Pilot.720p.HDTV.x264-CTU', 'The Mentalist - 1x01 - Pilot.HDTV.0TV', 'The Mentalist'], array_column($r->json('subtitulos'), 'release'));
        $this->assertSame([true, true, false], array_column($r->json('subtitulos'), 'seguro'));
    }

    public function test_anime_compara_solo_el_episodio_y_pelicula_se_fia_del_anio(): void
    {
        Http::fake([
            'anime-kitsu.strem.fun/*' => Http::response(['subtitles' => [
                $this->fila('https://subs5.strem.io/a', 'spa', 'Monster 01 [DVD]'),           // «01» sin prefijo: sin marca
                $this->fila('https://subs5.strem.io/b', 'spa', '[Grupo] Monster - E01'),        // E01: seguro
                $this->fila('https://subs5.strem.io/c', 'spa', '[Grupo] Monster - EP02'),       // otro episodio: fuera
            ]]),
            'api.themoviedb.org/*' => Http::response(['imdb_id' => 'tt1375666']),
            'opensubtitles-v3.strem.io/*' => Http::response(['subtitles' => [
                $this->fila('https://subs5.strem.io/m1', 'spa', 'Inception.2010.1080p.BluRay'),
                $this->fila('https://subs5.strem.io/m2', 'spa', 'Otra.Pelicula.1999.DVDRip'),
            ]]),
        ]);

        $a = $this->getJson('/catalogo/subtitulos?tipo=anime&id=10&nombre=Monster&episodio=1')->assertOk()->json('subtitulos');
        $this->assertSame([['[Grupo] Monster - E01', true], ['Monster 01 [DVD]', false]], array_map(fn ($f) => [$f['release'], $f['seguro']], $a));

        $p = $this->getJson('/catalogo/subtitulos?tipo=pelicula&id=27205&nombre=Origen&anio=2010')->assertOk()->json('subtitulos');
        $this->assertSame([['Inception.2010.1080p.BluRay', true], ['Otra.Pelicula.1999.DVDRip', false]], array_map(fn ($f) => [$f['release'], $f['seguro']], $p));
        $sin = $this->getJson('/catalogo/subtitulos?tipo=pelicula&id=27205&nombre=Origen')->assertOk()->json('subtitulos');
        $this->assertSame([false, false], array_column($sin, 'seguro'));   // sin año no se puede afirmar nada
    }

    public function test_los_nombres_de_lanzamiento_no_llevan_etiquetas_html(): void
    {
        Http::fake([
            'api.themoviedb.org/*' => Http::response(['imdb_id' => 'tt1196946']),
            'opensubtitles-v3.strem.io/*' => Http::response(['subtitles' => [$this->fila('https://subs5.strem.io/h', 'spa', 'The Mentalist - S1E1<br />Pilot <b>x</b>')]]),
        ]);
        $this->getJson('/catalogo/subtitulos?tipo=serie&id=5920&nombre=x&temporada=1&episodio=1')->assertOk()->assertJsonPath('subtitulos.0.release', 'The Mentalist - S1E1 Pilot x');
    }

    public function test_si_no_se_puede_resolver_el_imdb_no_hay_subtitulos_pero_no_es_un_error(): void
    {
        Http::fake(['api.themoviedb.org/*' => Http::response([], 404)]);
        $this->getJson('/catalogo/subtitulos?tipo=pelicula&id=1&nombre=x')->assertOk()->assertJsonPath('subtitulos', []);
    }

    public function test_si_stremio_cae_y_no_hay_otra_fuente_se_avisa(): void
    {
        Http::fake(['api.themoviedb.org/*' => Http::response(['imdb_id' => 'tt1375666']), 'opensubtitles-v3.strem.io/*' => Http::response('', 500)]);
        $this->getJson('/catalogo/subtitulos?tipo=pelicula&id=1&nombre=x')->assertStatus(502)->assertJsonPath('estado', 'no_disponible');
    }

    public function test_mezcla_ambas_fuentes_sin_repetir_el_mismo_lanzamiento_y_pone_stremio_primero_en_anime(): void
    {
        config(['services.opensubtitles.key' => 'clave-os']);
        $os = ['id' => '1', 'type' => 'subtitle', 'attributes' => ['language' => 'es', 'release' => 'Monster.S01E01.1080p', 'download_count' => 900, 'from_trusted' => true, 'files' => [['file_id' => 555, 'file_name' => 'x.srt']], 'feature_details' => ['parent_title' => 'Monster']]];
        $otro = ['id' => '2', 'type' => 'subtitle', 'attributes' => ['language' => 'es', 'release' => 'Monster.S01E01.720p.OTRO', 'download_count' => 5, 'files' => [['file_id' => 556, 'file_name' => 'y.srt']], 'feature_details' => ['parent_title' => 'Monster']]];
        Http::fake([
            'api.opensubtitles.com/*' => Http::response(['data' => [$os, $otro]]),
            'anime-kitsu.strem.fun/*' => Http::response(['subtitles' => [$this->fila('https://subs5.strem.io/m1', 'spa', 'Monster.S01E01.1080p'), $this->fila('https://subs5.strem.io/m2', 'spa', 'Monster.S01E01.480p.DVD')]]),
        ]);

        $r = $this->getJson('/catalogo/subtitulos?tipo=anime&id=10&nombre=Monster&episodio=1&anio=2004&release=Monster.S01E01.1080p')->assertOk();
        $filas = $r->json('subtitulos');
        $this->assertSame(['stremio', 'stremio', 'opensubtitles'], array_column($filas, 'fuente'));   // Stremio primero; «1080p» repetido solo una vez
        $this->assertSame([900, 0, 5], array_column($filas, 'descargas'));   // el repetido conserva los datos de OpenSubtitles pero se descarga por Stremio
        $this->assertMatchesRegularExpression('/\As[0-9a-f]{16}\z/', $filas[0]['id']);
        $this->assertTrue($filas[0]['confiable']);
        $this->assertSame(['Monster.S01E01.1080p', 'Monster.S01E01.480p.DVD', 'Monster.S01E01.720p.OTRO'], array_column($filas, 'release'));
    }

    public function test_un_lanzamiento_repetido_en_ambas_fuentes_se_descarga_gratis_por_stremio_con_los_datos_de_opensubtitles(): void
    {
        config(['services.opensubtitles.key' => 'clave-os']);
        $os = ['id' => '1', 'type' => 'subtitle', 'attributes' => ['language' => 'es', 'release' => 'The.Mentalist.S01E01.720p.HDTV', 'download_count' => 777, 'from_trusted' => true, 'files' => [['file_id' => 4242, 'file_name' => 'x.srt']]]];
        Http::fake([
            'api.opensubtitles.com/*' => Http::response(['data' => [$os]]),
            'api.themoviedb.org/*' => Http::response(['imdb_id' => 'tt1196946']),
            'opensubtitles-v3.strem.io/*' => Http::response(['subtitles' => [$this->fila('https://subs5.strem.io/mm', 'spa', 'The.Mentalist.S01E01.720p.HDTV')]]),
            'subs5.strem.io/*' => Http::response(self::SRT),
        ]);
        $filas = $this->getJson('/catalogo/subtitulos?tipo=serie&id=5920&nombre=x&temporada=1&episodio=1')->assertOk()->json('subtitulos');
        $this->assertCount(1, $filas);
        $this->assertSame(['stremio', 777, true, true], [$filas[0]['fuente'], $filas[0]['descargas'], $filas[0]['confiable'], $filas[0]['seguro']]);
        $this->get('/catalogo/subtitulos/'.$filas[0]['id'])->assertOk()->assertSee('WEBVTT');
        $this->assertCount(0, Http::recorded(fn (Request $p) => str_ends_with($p->url(), '/download')));   // no se gastó cuota de OpenSubtitles
    }

    public function test_descarga_por_codigo_convierte_a_webvtt_y_se_guarda_en_cache(): void
    {
        Http::fake([
            'api.themoviedb.org/*' => Http::response(['imdb_id' => 'tt1375666']),
            'opensubtitles-v3.strem.io/*' => Http::response(['subtitles' => [$this->fila('https://subs5.strem.io/en/download/x/file/99', 'spa', 'Inception.2010')]]),
            'subs5.strem.io/*' => Http::response(self::SRT),
        ]);
        $codigo = $this->getJson('/catalogo/subtitulos?tipo=pelicula&id=1&nombre=x')->json('subtitulos.0.id');

        $r = $this->get('/catalogo/subtitulos/'.$codigo)->assertOk()->assertHeader('X-Content-Type-Options', 'nosniff');
        $this->assertStringStartsWith('text/vtt', $r->headers->get('Content-Type'));
        $this->assertSame("WEBVTT\n\n00:00:13.000 --> 00:00:14.500\nHola <i>mundo</i>\n\n00:01:02.500 --> 00:01:04.250\nAdiós\n", $r->getContent());
        $this->get('/catalogo/subtitulos/'.$codigo)->assertOk();   // desde la caché
        $this->assertCount(1, Http::recorded(fn (Request $p) => str_starts_with($p->url(), 'https://subs5.strem.io/')));
    }

    public function test_descarga_acepta_gzip_y_rechaza_codigos_desconocidos_caducados_o_ficheros_raros(): void
    {
        Http::fake([
            'api.themoviedb.org/*' => Http::response(['imdb_id' => 'tt1375666']),
            'opensubtitles-v3.strem.io/*' => Http::response(['subtitles' => [$this->fila('https://subs5.strem.io/gz', 'spa', 'A'), $this->fila('https://subs5.strem.io/raro', 'spa', 'B')]]),
            'subs5.strem.io/gz' => Http::response(gzencode(self::SRT)),
            'subs5.strem.io/raro' => Http::response('<html>no es un srt</html>'),
        ]);
        $ids = array_column($this->getJson('/catalogo/subtitulos?tipo=pelicula&id=1&nombre=x')->json('subtitulos'), 'id', 'release');

        $this->get('/catalogo/subtitulos/'.$ids['A'])->assertOk()->assertSee('WEBVTT');
        $this->get('/catalogo/subtitulos/'.$ids['B'])->assertStatus(502);
        $this->get('/catalogo/subtitulos/s0123456789abcdef')->assertStatus(404)->assertJsonPath('estado', 'caducado');   // código que no salió de una búsqueda
        $this->get('/catalogo/subtitulos/sXYZ')->assertNotFound();                                                       // no encaja con el formato
        $this->get('/catalogo/subtitulos/s0123456789abcdef0')->assertNotFound();
    }
}
