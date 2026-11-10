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
        config(['session.driver' => 'array', 'services.streaming.secret' => str_repeat('c', 64)]);
        Http::preventStrayRequests();
    }

    private function fuente(): array
    {
        return ['fuentes_reproduccion' => [$this->referencia => ['proveedor' => 'lat-team', 'url' => 'https://lat-team.com/api/download/passkey-privada', 'caduca' => time() + 1800]]];
    }

    public function test_ciclo_y_aislamiento_de_sesion(): void
    {
        Http::fake([
            'lat-team.com/*' => Http::response('torrent'),
            '127.0.0.1:43127/sesiones' => Http::response(['id' => $this->id, 'estado' => 'preparando', 'privado' => 'secreto'], 201),
            '127.0.0.1:43127/sesiones/*' => Http::response(['estado' => 'listo', 'progreso' => 0.5, 'descargados' => 1, 'velocidad' => 2, 'pares' => 3, 'videos' => [['indice' => 0, 'tamano' => 10, 'tipo' => 'video/mp4', 'nombre' => 'secreto']]]),
        ]);
        $respuesta = $this->withSession($this->fuente())->postJson('/reproducciones', ['referencia' => $this->referencia]);
        $respuesta->assertCreated()->assertExactJson(['id' => $this->id, 'estado' => 'preparando']);
        Http::assertSent(fn (Request $r) => $r->url() === 'http://127.0.0.1:43127/sesiones' && $r->body() === 'torrent' && $r->hasHeader('Authorization', 'Bearer '.str_repeat('c', 64)));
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
        $this->withSession(['fuentes_reproduccion' => [$this->referencia => ['proveedor' => 'lat-team', 'url' => 'https://lat-team.com.evil.test/a', 'caduca' => time() + 1800]]])->postJson('/reproducciones', ['referencia' => $this->referencia])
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
            if ($url === 'https://lat-team.com/api/download/passkey-privada') {
                return Http::response('torrent');
            }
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
            'lat-team.com/*' => Http::response('torrent'),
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
        foreach (['/reproducciones/'.$this->id, '/reproducciones/'.$this->id.'/video/0'] as $url) {
            $this->assertNull($rutas->match(\Illuminate\Http\Request::create($url))->locksFor());
        }
    }

    public function test_limite_y_redireccion_no_envian_torrent_al_motor(): void
    {
        Http::fake(['lat-team.com/*' => Http::sequence()->push(str_repeat('x', 1048577))->push('', 302, ['Location' => 'http://127.0.0.1'])]);
        $this->withSession($this->fuente())->postJson('/reproducciones', ['referencia' => $this->referencia])
            ->assertStatus(413)
            ->assertExactJson(['error' => 'Este torrent es demasiado grande para reproducirlo.']);
        $this->withSession($this->fuente())->postJson('/reproducciones', ['referencia' => $this->referencia])->assertStatus(502);
        Http::assertSentCount(2);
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

    public function test_rango_insatisfacible_conserva_cabecera_sin_filtrar_error(): void
    {
        Http::fake(['*' => Http::response('secreto', 416, ['Content-Range' => 'bytes */10'])]);
        $respuesta = $this->withSession(['reproducciones' => [$this->id]])->get('/reproducciones/'.$this->id.'/video/0', ['Range' => 'bytes=0-1,3-4']);
        $respuesta->assertStatus(416)->assertHeader('Content-Range', 'bytes */10');
        $this->assertStringNotContainsString('secreto', $respuesta->getContent());
    }

    public function test_error_de_red_no_expone_secretos(): void
    {
        Http::fake(['*' => Http::failedConnection('passkey-privada secreto')]);
        $respuesta = $this->withSession($this->fuente())->postJson('/reproducciones', ['referencia' => $this->referencia])->assertStatus(502);
        $this->assertStringNotContainsString('passkey', $respuesta->getContent());
        $this->assertStringNotContainsString('secreto', $respuesta->getContent());
    }
}
