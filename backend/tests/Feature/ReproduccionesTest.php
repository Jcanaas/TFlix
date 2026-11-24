<?php

namespace Tests\Feature;

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class ReproduccionesTest extends TestCase
{
    private string $referencia;

    private string $id;

    protected function setUp(): void
    {
        parent::setUp();
        $this->referencia = str_repeat('a', 64);
        $this->id = str_repeat('b', 64);
        config(['session.driver' => 'array', 'services.streaming.secret' => str_repeat('c', 64), 'services.streaming.trackers' => 'udp://tracker.example:80/announce']);
        Http::preventStrayRequests();
    }

    private function fuente(): array
    {
        return ['fuentes_reproduccion' => [$this->referencia => ['proveedor' => 'mejortorrent', 'info_hash' => str_repeat('a', 40), 'file_index' => 0, 'nombre' => 'Título 1080p', 'caduca' => time() + 1800]]];
    }

    public function test_ciclo_y_aislamiento_de_sesion(): void
    {
        Http::fake([
            '127.0.0.1:43127/sesiones' => Http::response(['id' => $this->id, 'estado' => 'preparando', 'privado' => 'secreto'], 201),
            '127.0.0.1:43127/sesiones/*' => Http::response(['estado' => 'listo', 'progreso' => 0.5, 'descargados' => 1, 'velocidad' => 2, 'pares' => 3, 'videos' => [['indice' => 0, 'tamano' => 10, 'tipo' => 'video/mp4', 'nombre' => 'secreto']]]),
        ]);
        $respuesta = $this->withSession($this->fuente())->postJson('/reproducciones', ['referencia' => $this->referencia]);
        $respuesta->assertCreated()->assertExactJson(['id' => $this->id, 'estado' => 'preparando']);
        Http::assertSent(fn (Request $r) => $r->url() === 'http://127.0.0.1:43127/sesiones'
            && $r['fileIdx'] === 0
            && str_contains($r['magnet'], 'urn:btih:'.str_repeat('a', 40))
            && str_contains($r['magnet'], 'tr=udp%3A%2F%2Ftracker.example%3A80%2Fannounce')
            && $r->hasHeader('Authorization', 'Bearer '.str_repeat('c', 64)));
        $this->withSession(['reproducciones' => [$this->id]])->getJson('/reproducciones/'.$this->id)->assertOk()->assertJsonMissing(['nombre' => 'secreto']);
        $this->withSession(['reproducciones' => []])->getJson('/reproducciones/'.$this->id)->assertNotFound();
    }

    public function test_rechaza_sesiones_cookie_referencias_ajenas_y_urls_arbitrarias(): void
    {
        Http::fake();
        config(['session.driver' => 'cookie']);
        $this->postJson('/reproducciones', ['referencia' => $this->referencia])
            ->assertStatus(503)
            ->assertExactJson(['error' => 'Las fuentes y la reproducción no están disponibles ahora mismo por un problema de configuración del servidor. Avisa a quien administra TFlix.']);
        $this->getJson('/catalogo/fuentes?tipo=pelicula&id=1&nombre=X')->assertStatus(503);
        config(['session.driver' => 'array']);
        $this->postJson('/reproducciones', ['referencia' => $this->referencia])
            ->assertStatus(404)
            ->assertExactJson(['error' => 'Esta fuente ya no está disponible; busca las fuentes de nuevo y elige otra.']);
        $this->postJson('/reproducciones', ['referencia' => $this->referencia, 'url' => 'http://127.0.0.1'])
            ->assertStatus(422)
            ->assertExactJson(['error' => 'La solicitud de reproducción no es válida; busca las fuentes de nuevo.']);
        $this->withSession(['fuentes_reproduccion' => [$this->referencia => ['proveedor' => 'Torrentio', 'info_hash' => 'not-an-info-hash', 'file_index' => 0, 'nombre' => 'Titulo', 'caduca' => time() + 1800]]])->postJson('/reproducciones', ['referencia' => $this->referencia])
            ->assertStatus(404)
            ->assertExactJson(['error' => 'Esta fuente ya no está disponible; busca las fuentes de nuevo y elige otra.']);
        Http::assertNothingSent();
    }

    public function test_rechaza_segunda_reproduccion_y_referencias_caducadas(): void
    {
        Http::fake();
        $this->withSession($this->fuente() + ['reproducciones' => [$this->id], 'reproduccion_caduca' => time() + 360])->postJson('/reproducciones', ['referencia' => $this->referencia])
            ->assertStatus(409)
            ->assertExactJson(['error' => 'Ya hay una reproducción en marcha en esta sesión; detén la anterior primero.']);
        $fuente = $this->fuente();
        $fuente['fuentes_reproduccion'][$this->referencia]['caduca'] = time() - 1;
        $this->withSession($fuente + ['reproducciones' => []])->postJson('/reproducciones', ['referencia' => $this->referencia])->assertNotFound();
        Http::assertNothingSent();
    }

    public function test_detener_libera_el_hueco_y_permite_reproducir_otra_vez(): void
    {
        $otra = str_repeat('d', 64);
        $creadas = [];
        Http::fake(function (Request $peticion) use (&$creadas, $otra) {
            $url = $peticion->url();
            if ($url === 'http://127.0.0.1:43127/sesiones' && $peticion->method() === 'POST') {
                $creadas[] = $creadas === [] ? $this->id : $otra;

                return Http::response(['id' => $creadas[count($creadas) - 1], 'estado' => 'preparando'], 201);
            }
            if ($peticion->method() === 'DELETE') {
                return Http::response('', $url === 'http://127.0.0.1:43127/sesiones/'.$this->id ? 204 : 404);
            }

            return Http::response(['estado' => 'listo', 'progreso' => 0.5, 'descargados' => 1, 'velocidad' => 2, 'pares' => 3, 'videos' => [['indice' => 0, 'tamano' => 10, 'tipo' => 'video/mp4']]]);
        });
        $this->withSession($this->fuente())->postJson('/reproducciones', ['referencia' => $this->referencia])
            ->assertCreated()->assertExactJson(['id' => $this->id, 'estado' => 'preparando']);
        $this->withSession(['reproducciones' => [$this->id], 'reproduccion_caduca' => time() + 360])
            ->deleteJson('/reproducciones/'.$this->id)->assertNoContent();
        $this->withSession($this->fuente())->postJson('/reproducciones', ['referencia' => $this->referencia])
            ->assertCreated()->assertExactJson(['id' => $otra, 'estado' => 'preparando']);
        $this->withSession(['reproducciones' => [$otra], 'reproduccion_caduca' => time() + 360])
            ->deleteJson('/reproducciones/'.$otra)->assertStatus(404)->assertContent('');
        Http::assertSent(fn (Request $r) => $r->method() === 'DELETE' && $r->url() === 'http://127.0.0.1:43127/sesiones/'.$this->id);
        Http::assertSent(fn (Request $r) => $r->method() === 'DELETE' && $r->url() === 'http://127.0.0.1:43127/sesiones/'.$otra);
    }

    public function test_el_hueco_olvidado_caduca_y_limpia_la_sesion_del_motor(): void
    {
        $nueva = str_repeat('e', 64);
        Http::fake([
            '127.0.0.1:43127/sesiones' => Http::response(['id' => $nueva, 'estado' => 'preparando'], 201),
            '127.0.0.1:43127/sesiones/*' => Http::response('', 204),
        ]);
        // El navegador perdió el id al cerrarse durante el arranque: el hueco caduca solo y no bloquea con 409.
        $this->withSession($this->fuente() + ['reproducciones' => [$this->id], 'reproduccion_caduca' => time() - 1])
            ->postJson('/reproducciones', ['referencia' => $this->referencia])
            ->assertCreated()->assertExactJson(['id' => $nueva, 'estado' => 'preparando']);
        Http::assertSent(fn (Request $r) => $r->method() === 'DELETE' && $r->url() === 'http://127.0.0.1:43127/sesiones/'.$this->id);
    }

    public function test_avisa_si_el_servicio_de_streaming_no_esta_configurado(): void
    {
        config(['session.driver' => 'file', 'cache.default' => 'file', 'services.streaming.secret' => null]);
        $this->postJson('/reproducciones', ['referencia' => $this->referencia])
            ->assertStatus(503)
            ->assertExactJson(['error' => 'La reproducción no está disponible ahora mismo: el servicio de streaming está detenido o sin configurar.']);
        Http::assertNothingSent();
    }

    public function test_rechaza_cache_no_compartida_con_sesion_file(): void
    {
        config(['session.driver' => 'file', 'cache.default' => 'array']);
        $this->getJson('/catalogo/fuentes?tipo=pelicula&id=1&nombre=X')->assertStatus(503);
        $this->postJson('/reproducciones', ['referencia' => $this->referencia])->assertStatus(503);
    }

    public function test_solo_las_rutas_mutables_bloquean_sesion(): void
    {
        $rutas = app('router')->getRoutes();
        foreach (['POST /reproducciones', 'DELETE /reproducciones/'.$this->id, 'GET /catalogo/fuentes'] as $ruta) {
            [$metodo, $url] = explode(' ', $ruta);
            $this->assertSame(300, $rutas->match(\Illuminate\Http\Request::create($url, $metodo))->locksFor());
        }
        foreach (['/reproducciones/'.$this->id, '/reproducciones/'.$this->id.'/video/0', '/reproducciones/'.$this->id.'/eventos'] as $url) {
            $this->assertNull($rutas->match(\Illuminate\Http\Request::create($url))->locksFor());
        }
    }

    public function test_requiere_trackers_protegidos_para_generar_el_magnet(): void
    {
        Http::fake();
        config(['services.streaming.trackers' => '']);
        $this->withSession($this->fuente())->postJson('/reproducciones', ['referencia' => $this->referencia])
            ->assertStatus(503)
            ->assertExactJson(['error' => 'La reproducción no está disponible ahora mismo: el servicio de streaming está detenido o sin configurar.']);
        Http::assertNothingSent();
    }

    public function test_rango_head_y_eliminacion(): void
    {
        Http::fake(fn (Request $r) => $r->method() === 'DELETE' ? Http::response('', 204) : Http::response('cde', 206, ['Content-Type' => 'video/mp4', 'Content-Length' => '3', 'Content-Range' => 'bytes 2-4/10', 'Accept-Ranges' => 'bytes']));
        $sesion = ['reproducciones' => [$this->id]];
        $respuesta = $this->withSession($sesion)->get('/reproducciones/'.$this->id.'/video/0', ['Range' => 'bytes=2-4']);
        $respuesta->assertStatus(206)->assertHeader('Content-Range', 'bytes 2-4/10');
        $this->assertSame('cde', $respuesta->streamedContent());
        $this->withSession($sesion)->call('HEAD', '/reproducciones/'.$this->id.'/video/0', [], [], [], ['HTTP_RANGE' => 'bytes=2-4'])->assertStatus(206);
        $this->withSession($sesion)->deleteJson('/reproducciones/'.$this->id)->assertNoContent();
        Http::assertSent(fn (Request $r) => $r->hasHeader('Range', 'bytes=2-4'));
        Http::assertSent(fn (Request $r) => $r->method() === 'GET' && str_ends_with($r->url(), '/video/0'));
    }

    public function test_video_compatible_reenvia_el_mp4_convertido_con_el_inicio(): void
    {
        Http::fake(['127.0.0.1:43127/*' => Http::response('mp4-con-aac', 200, ['Content-Type' => 'video/mp4'])]);
        $respuesta = $this->withSession(['reproducciones' => [$this->id]])->get('/reproducciones/'.$this->id.'/video/0/compatible?inicio=125');
        $respuesta->assertOk()->assertHeader('Content-Type', 'video/mp4')->assertHeader('X-Content-Type-Options', 'nosniff');
        $this->assertSame('mp4-con-aac', $respuesta->streamedContent());
        Http::assertSent(fn (Request $r) => $r->method() === 'GET' && str_ends_with($r->url(), '/sesiones/'.$this->id.'/video/0/compatible?inicio=125&audio=0'));
    }

    public function test_video_compatible_pasa_la_pista_de_audio_elegida_y_valida_su_valor(): void
    {
        Http::fake(['127.0.0.1:43127/*' => Http::response('mp4', 200, ['Content-Type' => 'video/mp4'])]);
        $sesion = ['reproducciones' => [$this->id]];
        $this->withSession($sesion)->get('/reproducciones/'.$this->id.'/video/0/compatible?inicio=5&audio=2')->assertOk();
        Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/video/0/compatible?inicio=5&audio=2'));
        foreach (['x', '-1', '32', '01', '1.5'] as $audio) {
            $this->withSession($sesion)->get('/reproducciones/'.$this->id.'/video/0/compatible?audio='.$audio)->assertStatus(422);
        }
    }

    public function test_pistas_devuelve_solo_los_campos_esperados_y_rechaza_respuestas_raras(): void
    {
        $sesion = ['reproducciones' => [$this->id]];
        Http::fake(['127.0.0.1:43127/*' => Http::sequence()
            ->push(['pistas' => [['indice' => 0, 'idioma' => 'spa', 'titulo' => 'Castellano', 'codec' => 'ac3', 'canales' => 6, 'secreto' => 'x'], ['indice' => 1, 'idioma' => 'eng', 'titulo' => '', 'codec' => 'aac', 'canales' => null]]])
            ->push(['pistas' => [['indice' => 'a']]])
            ->push(['pistas' => 'no']), ]);
        $this->withSession($sesion)->getJson('/reproducciones/'.$this->id.'/video/0/pistas')->assertOk()->assertExactJson(['pistas' => [
            ['indice' => 0, 'idioma' => 'spa', 'titulo' => 'Castellano', 'codec' => 'ac3', 'canales' => 6],
            ['indice' => 1, 'idioma' => 'eng', 'titulo' => '', 'codec' => 'aac', 'canales' => null],
        ]]);
        $this->withSession($sesion)->getJson('/reproducciones/'.$this->id.'/video/0/pistas')->assertStatus(502);
        $this->withSession($sesion)->getJson('/reproducciones/'.$this->id.'/video/0/pistas')->assertStatus(502);
        $this->withSession(['reproducciones' => []])->getJson('/reproducciones/'.$this->id.'/video/0/pistas')->assertNotFound();
    }

    public function test_video_compatible_rechaza_inicio_no_valido_y_sesiones_ajenas(): void
    {
        Http::fake();
        foreach (['abc', '-1', '86401', '01', '1.2345', '.5'] as $inicio) {
            $this->withSession(['reproducciones' => [$this->id]])->get('/reproducciones/'.$this->id.'/video/0/compatible?inicio='.$inicio)->assertStatus(422);
        }
        $this->withSession(['reproducciones' => []])->get('/reproducciones/'.$this->id.'/video/0/compatible')->assertNotFound();
        $this->withSession(['reproducciones' => []])->get('/reproducciones/'.$this->id.'/video/0/duracion')->assertNotFound();
        Http::assertNothingSent();
    }

    public function test_video_compatible_explica_si_falta_ffmpeg_y_no_acepta_otro_tipo(): void
    {
        Http::fake(['127.0.0.1:43127/*' => Http::response(['error' => 'conversión no disponible'], 503)]);
        $this->withSession(['reproducciones' => [$this->id]])->get('/reproducciones/'.$this->id.'/video/0/compatible')
            ->assertStatus(503)->assertJson(['error' => 'La conversión de audio no está disponible en el servicio de streaming.']);
    }

    public function test_video_compatible_rechaza_un_tipo_inesperado_del_motor(): void
    {
        Http::fake(['127.0.0.1:43127/*' => Http::response('<html>', 200, ['Content-Type' => 'text/html'])]);
        $this->withSession(['reproducciones' => [$this->id]])->get('/reproducciones/'.$this->id.'/video/0/compatible')->assertStatus(502);
    }

    public function test_duracion_valida_la_respuesta_del_motor(): void
    {
        Http::fake(['127.0.0.1:43127/*' => Http::sequence()->push(['duracion' => 2580.5])->push(['duracion' => null])->push(['duracion' => 'mucho'])]);
        $sesion = ['reproducciones' => [$this->id]];
        $this->withSession($sesion)->getJson('/reproducciones/'.$this->id.'/video/0/duracion')->assertOk()->assertExactJson(['duracion' => 2580.5]);
        $this->withSession($sesion)->getJson('/reproducciones/'.$this->id.'/video/0/duracion')->assertOk()->assertExactJson(['duracion' => null]);
        $this->withSession($sesion)->getJson('/reproducciones/'.$this->id.'/video/0/duracion')->assertStatus(502);
    }

    public function test_compatible_acepta_segundos_decimales(): void
    {
        Http::fake(['127.0.0.1:43127/*' => Http::response('mp4', 200, ['Content-Type' => 'video/mp4'])]);
        $this->withSession(['reproducciones' => [$this->id]])->get('/reproducciones/'.$this->id.'/video/0/compatible?inicio=9.92&audio=1')->assertOk();
        Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/video/0/compatible?inicio=9.92&audio=1'));
    }

    public function test_compatible_pasa_el_subtitulo_de_imagen_a_incrustar_y_lo_valida(): void
    {
        Http::fake(['127.0.0.1:43127/*' => Http::response('mp4', 200, ['Content-Type' => 'video/mp4'])]);
        $sesion = ['reproducciones' => [$this->id]];
        $this->withSession($sesion)->get('/reproducciones/'.$this->id.'/video/0/compatible?inicio=10&audio=1&sub=3')->assertOk();
        Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/video/0/compatible?inicio=10&audio=1&sub=3'));
        foreach (['x', '-1', '64', '01', '1.5'] as $sub) {
            $this->withSession($sesion)->get('/reproducciones/'.$this->id.'/video/0/compatible?sub='.$sub)->assertStatus(422);
        }
    }

    public function test_inicio_real_valida_y_reenvia_el_segundo_medido(): void
    {
        $sesion = ['reproducciones' => [$this->id]];
        Http::fake(['127.0.0.1:43127/*' => Http::sequence()->push(['inicio' => 9.92, 'retardo' => 0.08])->push(['inicio' => 'x'])->push(['inicio' => -1])]);
        $this->withSession($sesion)->getJson('/reproducciones/'.$this->id.'/video/0/inicio-real?inicio=12.5')->assertOk()->assertExactJson(['inicio' => 9.92, 'retardo' => 0.08]);
        Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/inicio-real?inicio=12.5'));
        $this->withSession($sesion)->getJson('/reproducciones/'.$this->id.'/video/0/inicio-real?inicio=3')->assertStatus(502);
        $this->withSession($sesion)->getJson('/reproducciones/'.$this->id.'/video/0/inicio-real?inicio=3')->assertStatus(502);
        foreach (['', 'abc', '1.2345', '86401', '01'] as $inicio) {
            $this->withSession($sesion)->getJson('/reproducciones/'.$this->id.'/video/0/inicio-real?inicio='.$inicio)->assertStatus(422);
        }
        $this->withSession(['reproducciones' => []])->getJson('/reproducciones/'.$this->id.'/video/0/inicio-real?inicio=3')->assertNotFound();
    }

    public function test_subtitulos_devuelve_solo_los_campos_esperados_y_rechaza_respuestas_raras(): void
    {
        $sesion = ['reproducciones' => [$this->id]];
        Http::fake(['127.0.0.1:43127/*' => Http::sequence()
            ->push(['subtitulos' => [['indice' => 0, 'idioma' => 'spa', 'titulo' => 'Castellano', 'codec' => 'subrip', 'texto' => true, 'forzado' => false, 'secreto' => 'x'], ['indice' => 1, 'idioma' => 'eng', 'titulo' => '', 'codec' => 'hdmv_pgs_subtitle', 'texto' => false, 'forzado' => false]]])
            ->push(['subtitulos' => [['indice' => 0, 'idioma' => 'spa']]])
            ->push(['subtitulos' => 'no']), ]);
        $this->withSession($sesion)->getJson('/reproducciones/'.$this->id.'/video/0/subtitulos')->assertOk()->assertExactJson(['subtitulos' => [
            ['indice' => 0, 'idioma' => 'spa', 'titulo' => 'Castellano', 'codec' => 'subrip', 'texto' => true, 'forzado' => false],
            ['indice' => 1, 'idioma' => 'eng', 'titulo' => '', 'codec' => 'hdmv_pgs_subtitle', 'texto' => false, 'forzado' => false],
        ]]);
        $this->withSession($sesion)->getJson('/reproducciones/'.$this->id.'/video/0/subtitulos')->assertStatus(502);
        $this->withSession($sesion)->getJson('/reproducciones/'.$this->id.'/video/0/subtitulos')->assertStatus(502);
    }

    public function test_subtitulo_reenvia_el_webvtt_y_valida_pista_y_ventana(): void
    {
        $sesion = ['reproducciones' => [$this->id]];
        Http::fake(['127.0.0.1:43127/*' => Http::sequence()->push("WEBVTT\n\n00:13.000 --> 00:14.000\nTRECE\n", 200, ['Content-Type' => 'text/vtt'])->push('<html>', 200)]);
        $r = $this->withSession($sesion)->get('/reproducciones/'.$this->id.'/video/0/subtitulo/2?desde=10.5');
        $r->assertOk()->assertHeader('X-Content-Type-Options', 'nosniff');
        $this->assertStringStartsWith('text/vtt', $r->headers->get('Content-Type'));
        $this->assertStringContainsString('TRECE', $r->getContent());
        Http::assertSent(fn (Request $q) => str_ends_with($q->url(), '/video/0/subtitulo/2?desde=10.5'));
        $this->withSession($sesion)->get('/reproducciones/'.$this->id.'/video/0/subtitulo/0?desde=1')->assertStatus(502);   // no es WebVTT
        foreach (['', 'desde=abc', 'desde=-1', 'desde=1.2345', 'desde=86401'] as $consulta) {
            $this->withSession($sesion)->get('/reproducciones/'.$this->id.'/video/0/subtitulo/0?'.$consulta)->assertStatus(422);
        }
        $this->withSession($sesion)->get('/reproducciones/'.$this->id.'/video/0/subtitulo/99?desde=1')->assertStatus(422);
        $this->withSession(['reproducciones' => []])->get('/reproducciones/'.$this->id.'/video/0/subtitulo/0?desde=1')->assertNotFound();
    }

    public function test_miniaturas_reenvia_solo_un_jpeg_valido_y_valida_la_ventana(): void
    {
        $sesion = ['reproducciones' => [$this->id]];
        $jpeg = "\xFF\xD8\xFF\xE0jpeg";
        Http::fake(['127.0.0.1:43127/*' => Http::sequence()
            ->push($jpeg, 200, ['Content-Type' => 'image/jpeg'])
            ->push('<html>', 200)
            ->push(['error' => 'x'], 429)
            ->push(['error' => 'x'], 503)
            ->push(str_repeat("\xFF\xD8\xFF", 200000), 200), ]);
        $r = $this->withSession($sesion)->get('/reproducciones/'.$this->id.'/video/0/miniaturas?ventana=3');
        $r->assertOk()->assertHeader('X-Content-Type-Options', 'nosniff');
        $this->assertSame('image/jpeg', $r->headers->get('Content-Type'));
        $this->assertSame($jpeg, $r->getContent());
        Http::assertSent(fn (Request $q) => str_ends_with($q->url(), '/video/0/miniaturas?ventana=3'));
        $this->withSession($sesion)->get('/reproducciones/'.$this->id.'/video/0/miniaturas?ventana=0')->assertStatus(502);   // no es un JPEG
        $this->withSession($sesion)->get('/reproducciones/'.$this->id.'/video/0/miniaturas?ventana=0')->assertStatus(429);
        $this->withSession($sesion)->get('/reproducciones/'.$this->id.'/video/0/miniaturas?ventana=0')->assertStatus(503);
        $this->withSession($sesion)->get('/reproducciones/'.$this->id.'/video/0/miniaturas?ventana=0')->assertStatus(502);   // demasiado grande
        foreach (['', 'ventana=abc', 'ventana=-1', 'ventana=720', 'ventana=01', 'ventana=1.5'] as $consulta) {
            $this->withSession($sesion)->get('/reproducciones/'.$this->id.'/video/0/miniaturas?'.$consulta)->assertStatus(422);
        }
        $this->withSession(['reproducciones' => []])->get('/reproducciones/'.$this->id.'/video/0/miniaturas?ventana=0')->assertNotFound();
    }

    public function test_eventos_envia_progreso_y_listo_con_url_local_de_video(): void
    {
        Http::fake(['127.0.0.1:43127/sesiones/'.$this->id => Http::response([
            'estado' => 'listo', 'progreso' => 0.25, 'descargados' => 1024, 'velocidad' => 128, 'pares' => 4,
            'videos' => [['indice' => 2, 'tamano' => 2048, 'tipo' => 'video/mp4']],
        ])]);
        $respuesta = $this->withSession(['reproducciones' => [$this->id]])->get('/reproducciones/'.$this->id.'/eventos');
        $respuesta->assertOk()->assertHeader('Content-Type', 'text/event-stream; charset=utf-8');
        $contenido = $respuesta->streamedContent();
        $this->assertStringContainsString('event: progress', $contenido);
        $this->assertStringContainsString('"peers":4', $contenido);
        $this->assertStringContainsString('event: ready', $contenido);
        $this->assertStringContainsString('/reproducciones/'.$this->id.'/video/2', $contenido);
    }

    public function test_rango_insatisfacible_conserva_cabecera_sin_filtrar_error(): void
    {
        Http::fake(['*' => Http::response('secreto', 416, ['Content-Range' => 'bytes */10'])]);
        $respuesta = $this->withSession(['reproducciones' => [$this->id]])->get('/reproducciones/'.$this->id.'/video/0', ['Range' => 'bytes=0-1,3-4']);
        $respuesta->assertStatus(416)->assertHeader('Content-Range', 'bytes */10');
        $this->assertStringNotContainsString('secreto', $respuesta->getContent());
    }

    public function test_error_de_red_no_expone_secretos(): void
    {
        Http::fake(['127.0.0.1:43127/sesiones' => Http::failedConnection('tracker-privado secreto')]);
        $respuesta = $this->withSession($this->fuente())->postJson('/reproducciones', ['referencia' => $this->referencia])->assertStatus(502);
        $this->assertStringNotContainsString('passkey', $respuesta->getContent());
        $this->assertStringNotContainsString('secreto', $respuesta->getContent());
    }
}
