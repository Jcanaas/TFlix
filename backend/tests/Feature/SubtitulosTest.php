<?php

namespace Tests\Feature;

use App\Servicios\OpenSubtitles;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class SubtitulosTest extends TestCase
{
    private const SRT = "\xEF\xBB\xBF1\r\n00:00:13,000 --> 00:00:14,500\r\n<font color=\"red\">Hola</font> <i>mundo</i>\r\n{\\an8}Segunda línea\r\n\r\n2\r\n00:01:02,5 --> 00:01:04,25\r\n<b>Adiós</b>\r\n";

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.opensubtitles' => ['key' => 'clave-os', 'usuario' => null, 'password' => null]]);
        Cache::flush();
        Http::preventStrayRequests();
        // Stremio y TMDB (IDs de IMDb) no son el objeto de estas pruebas: sin respuesta útil por defecto. Las pruebas de Stremio tienen la suya.
        Http::fake(['api.themoviedb.org/*' => Http::response([], 404), 'opensubtitles-v3.strem.io/*' => Http::response(['subtitles' => []]), 'anime-kitsu.strem.fun/*' => Http::response(['subtitles' => []])]);
    }

    private function fila(int $archivo, string $release, array $extra = []): array
    {
        return ['id' => (string) $archivo, 'type' => 'subtitle', 'attributes' => array_merge([
            'language' => 'es', 'release' => $release, 'download_count' => 100, 'from_trusted' => false, 'hearing_impaired' => false,
            'ai_translated' => false, 'machine_translated' => false, 'files' => [['file_id' => $archivo, 'file_name' => $release.'.srt']],
        ], $extra)];
    }

    public function test_busca_pelicula_con_parametros_ordenados_y_clasifica_por_parecido_con_la_fuente(): void
    {
        Http::fake(['api.opensubtitles.com/*' => Http::response(['data' => [
            $this->fila(1, 'Otra.Pelicula.2010.720p.WEB', ['download_count' => 99999, 'from_trusted' => true]),
            $this->fila(2, 'Inception.2010.1080p.BluRay.x264-GRUPO'),
            $this->fila(3, 'Inception 2010 latino', ['language' => 'es-419']),
            $this->fila(4, 'Inception.2010.1080p.BluRay.x264-GRUPO', ['machine_translated' => true]),
            $this->fila(5, 'Inception subs', ['language' => 'en']),
            ['id' => 'x', 'attributes' => ['language' => 'es', 'files' => []]],
        ]])]);

        $r = $this->getJson('/catalogo/subtitulos?tipo=pelicula&id=27205&nombre=Origen&release='.urlencode('Inception.2010.1080p.BluRay.x264-GRUPO'))->assertOk();
        $this->assertSame([2, 1, 3], array_column($r->json('subtitulos'), 'id'));   // misma release primero; sin automáticos ni inglés ni filas rotas
        $this->assertSame(100, $r->json('subtitulos.0.afinidad'));
        $this->assertSame('latino', $r->json('subtitulos.2.idioma'));
        Http::assertSent(fn (Request $p) => $p->url() === 'https://api.opensubtitles.com/api/v1/subtitles?languages=es&tmdb_id=27205&type=movie'
            && $p->hasHeader('Api-Key', 'clave-os') && $p->hasHeader('User-Agent', 'TFlix v1.0') && ! $p->hasHeader('Authorization'));
        $this->assertCount(1, Http::recorded(fn (Request $p) => str_contains($p->url(), 'api.opensubtitles.com')));
    }

    public function test_busca_episodio_por_serie_temporada_y_episodio_y_anime_por_nombre(): void
    {
        Http::fake(['api.opensubtitles.com/*' => Http::response(['data' => []])]);
        $this->getJson('/catalogo/subtitulos?tipo=serie&id=5920&nombre=El%20mentalista&temporada=1&episodio=3')->assertOk()->assertJsonPath('subtitulos', []);
        Http::assertSent(fn (Request $p) => $p->url() === 'https://api.opensubtitles.com/api/v1/subtitles?episode_number=3&languages=es&parent_tmdb_id=5920&season_number=1&type=episode');
        $this->getJson('/catalogo/subtitulos?tipo=anime&id=10&nombre='.urlencode('Monster').'&episodio=2&anio=2004')->assertOk();
        Http::assertSent(fn (Request $p) => $p->url() === 'https://api.opensubtitles.com/api/v1/subtitles?episode_number=2&languages=es&query=monster&type=episode&year=2004');
    }

    public function test_anime_solo_conserva_subtitulos_de_la_serie_con_el_mismo_titulo(): void
    {
        $fila = function (int $id, string $padre) {
            $f = $this->fila($id, 'Monster.S01E01.'.$id);
            $f['attributes']['feature_details'] = ['parent_title' => $padre, 'title' => 'Episodio'];

            return $f;
        };
        Http::fake(['api.opensubtitles.com/*' => Http::response(['data' => [
            $fila(1, 'Monster'), $fila(2, 'Super Monsters'), $fila(3, 'Monster Girl Doctor'), $fila(4, 'MONSTER'), $fila(5, 'Mónster'),
        ]])]);

        $r = $this->getJson('/catalogo/subtitulos?tipo=anime&id=10&nombre=Monster&episodio=1&anio=2004')->assertOk();
        $this->assertEqualsCanonicalizing([1, 4, 5], array_column($r->json('subtitulos'), 'id'));
    }

    public function test_anio_solo_acepta_cuatro_cifras_razonables(): void
    {
        Http::fake();
        foreach (['abc', '20044', '1850', '2104', '-2004'] as $anio) {
            $this->getJson('/catalogo/subtitulos?tipo=anime&id=10&nombre=x&episodio=1&anio='.$anio)->assertStatus(422);
        }
        Http::assertNothingSent();
    }

    public function test_valida_parametros_y_avisa_si_falta_la_clave_o_falla_el_servicio(): void
    {
        Http::fake();
        foreach (['', 'tipo=otro&id=1&nombre=x', 'tipo=pelicula&id=0&nombre=x', 'tipo=pelicula&id=1&nombre=x&temporada=1', 'tipo=serie&id=1&nombre=x&extra=1', 'tipo=pelicula&id=1&nombre='] as $q) {
            $this->getJson('/catalogo/subtitulos?'.$q)->assertStatus(422);
        }
        Http::assertNothingSent();

        config(['services.opensubtitles.key' => '']);
        $this->getJson('/catalogo/subtitulos?tipo=pelicula&id=1&nombre=x')->assertOk()->assertJsonPath('subtitulos', []);   // sin clave y sin ID de IMDb: nada que ofrecer, no es un fallo
        $this->getJson('/catalogo/subtitulos/5')->assertStatus(503)->assertJsonPath('estado', 'sin_configurar');
    }

    public function test_errores_de_la_api_de_busqueda(): void
    {
        config(['services.opensubtitles.key' => 'clave-os']);
        Http::fake(['api.opensubtitles.com/*' => Http::sequence()->push([], 401)->push([], 500)->push(['data' => 'no'])]);
        $this->getJson('/catalogo/subtitulos?tipo=pelicula&id=1&nombre=x')->assertStatus(503)->assertJsonPath('estado', 'credenciales_invalidas');
        $this->getJson('/catalogo/subtitulos?tipo=pelicula&id=1&nombre=x')->assertStatus(502);
        $this->getJson('/catalogo/subtitulos?tipo=pelicula&id=1&nombre=x')->assertStatus(502);
    }

    public function test_descarga_sin_cuenta_convierte_a_webvtt_y_guarda_en_cache(): void
    {
        Http::fake([
            'api.opensubtitles.com/api/v1/download' => Http::response(['link' => 'https://www.opensubtitles.com/download/ABC/subfile/x.srt', 'remaining' => 4]),
            'www.opensubtitles.com/*' => Http::response(self::SRT),
        ]);

        $r = $this->get('/catalogo/subtitulos/123')->assertOk()->assertHeader('X-Content-Type-Options', 'nosniff');
        $this->assertStringStartsWith('text/vtt', $r->headers->get('Content-Type'));
        $this->assertSame("WEBVTT\n\n00:00:13.000 --> 00:00:14.500\nHola <i>mundo</i>\nSegunda línea\n\n00:01:02.500 --> 00:01:04.250\n<b>Adiós</b>\n", $r->getContent());
        Http::assertSent(fn (Request $p) => $p->url() === 'https://api.opensubtitles.com/api/v1/download' && $p['file_id'] === 123 && $p['sub_format'] === 'srt'
            && $p->hasHeader('Api-Key', 'clave-os') && ! $p->hasHeader('Authorization'));

        $this->get('/catalogo/subtitulos/123')->assertOk();   // la segunda sale de la caché: no gasta cuota
        Http::assertSentCount(2);
    }

    public function test_con_cuenta_inicia_sesion_una_vez_y_usa_el_token(): void
    {
        config(['services.opensubtitles.usuario' => 'ana', 'services.opensubtitles.password' => 'secreta']);
        Http::fake([
            'api.opensubtitles.com/api/v1/login' => Http::response(['token' => 'jwt-123', 'base_url' => 'api.opensubtitles.com', 'status' => 200]),
            'api.opensubtitles.com/api/v1/download' => Http::response(['link' => 'https://www.opensubtitles.com/download/ABC/subfile/x.srt']),
            'www.opensubtitles.com/*' => Http::response(self::SRT),
        ]);
        $this->get('/catalogo/subtitulos/1')->assertOk();
        $this->get('/catalogo/subtitulos/2')->assertOk();
        Http::assertSent(fn (Request $p) => str_ends_with($p->url(), '/login') && $p['username'] === 'ana' && $p['password'] === 'secreta');
        Http::assertSent(fn (Request $p) => str_ends_with($p->url(), '/download') && $p->hasHeader('Authorization', 'Bearer jwt-123'));
        Http::assertSentCount(5);   // un login + dos descargas (API + fichero)
    }

    public function test_si_el_inicio_de_sesion_falla_no_se_reintenta_y_se_descarga_sin_cuenta(): void
    {
        config(['services.opensubtitles.usuario' => 'ana', 'services.opensubtitles.password' => 'mala']);
        Http::fake([
            'api.opensubtitles.com/api/v1/login' => Http::response(['message' => 'Unauthorized'], 401),
            'api.opensubtitles.com/api/v1/download' => Http::response(['link' => 'https://www.opensubtitles.com/download/ABC/subfile/x.srt']),
            'www.opensubtitles.com/*' => Http::response(self::SRT),
        ]);
        $this->get('/catalogo/subtitulos/1')->assertOk();
        $this->get('/catalogo/subtitulos/2')->assertOk();
        Http::assertSentCount(5);   // un solo login fallido (después se espera 15 min), no uno por descarga
        Http::assertSent(fn (Request $p) => str_ends_with($p->url(), '/download') && ! $p->hasHeader('Authorization'));
    }

    public function test_cuota_agotada_credenciales_enlace_ajeno_y_ficheros_raros(): void
    {
        Http::fake(['api.opensubtitles.com/*' => Http::sequence()
            ->push(['message' => 'Your quota will be renewed in 07 hours and 30 minutes', 'remaining' => 0], 406)
            ->push([], 401)
            ->push(['link' => 'https://evil.example.com/x.srt'])
            ->push(['link' => 'http://www.opensubtitles.com/download/x.srt'])
            ->push(['link' => 'https://www.opensubtitles.com/download/vacio.srt'])]);
        Http::fake(['www.opensubtitles.com/*' => Http::response('esto no es un srt')]);

        $this->get('/catalogo/subtitulos/1')->assertStatus(429)->assertJsonPath('estado', 'cuota')->assertJsonFragment(['error' => 'Se agotó la cuota diaria de descargas de OpenSubtitles. Your quota will be renewed in 07 hours and 30 minutes']);
        $this->get('/catalogo/subtitulos/2')->assertStatus(503)->assertJsonPath('estado', 'credenciales_invalidas');
        $this->get('/catalogo/subtitulos/3')->assertStatus(502);   // host que no es de OpenSubtitles
        $this->get('/catalogo/subtitulos/4')->assertStatus(502);   // sin https
        $this->get('/catalogo/subtitulos/5')->assertStatus(502);   // no contiene ningún cue
        $this->get('/catalogo/subtitulos/abc')->assertNotFound();
        $this->get('/catalogo/subtitulos/0')->assertNotFound();
    }

    public function test_srt_a_webvtt_limpia_etiquetas_codificacion_y_cues_vacios(): void
    {
        $servicio = app(OpenSubtitles::class);
        $this->assertSame("WEBVTT\n\n00:00:01.000 --> 00:00:02.000\nCafé <u>ñu</u>\n", $servicio->srtAWebVtt("1\n00:00:01,000 --> 00:00:02,000\nCaf\xE9 <u>\xF1u</u> <script>x</script>\n"));   // Windows-1252
        $this->assertNull($servicio->srtAWebVtt("1\n00:00:01,000 --> 00:00:02,000\n{\\an8}\n\n2\nsin tiempos\n"));
        $this->assertNull($servicio->srtAWebVtt(''));
        $this->assertSame("WEBVTT\n\n00:00:05.100 --> 00:00:06.000\na -> b\n", $servicio->srtAWebVtt("00:00:05,1 --> 00:00:06,0\na --> b"));
    }

    public function test_afinidad_cuenta_palabras_en_comun_con_la_fuente(): void
    {
        $s = app(OpenSubtitles::class);
        $this->assertSame(100, $s->afinidad('Inception.2010.1080p.BluRay.x264-GRUPO', 'inception 2010 1080p bluray x264 grupo'));
        $this->assertSame(50, $s->afinidad('Inception.2010.720p', 'Inception 2010 1080p BluRay'));
        $this->assertSame(0, $s->afinidad('Otra cosa', ''));
        $this->assertSame(0, $s->afinidad('Otra cosa', 'Inception 2010'));
    }
}
