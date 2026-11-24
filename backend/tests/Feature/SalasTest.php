<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class SalasTest extends TestCase
{
    use RefreshDatabase;

    private User $ana;

    private User $beto;

    private User $carla;

    protected function setUp(): void
    {
        parent::setUp();
        $this->ana = User::factory()->create(['name' => 'Ana']);
        $this->beto = User::factory()->create(['name' => 'Beto']);
        $this->carla = User::factory()->create(['name' => 'Carla']);
        foreach ([[$this->ana, $this->beto], [$this->beto, $this->ana], [$this->carla, $this->ana]] as [$uno, $otro]) {
            $this->actingAs($uno)->putJson("/comunidad/usuarios/{$otro->id}/seguir")->assertOk();   // Carla sigue a Ana pero no es su amiga
        }
    }

    private function sala(): string
    {
        return $this->actingAs($this->ana)->postJson('/comunidad/salas', ['clave' => 'tmdb-pelicula-27205', 'titulo' => 'Origen'])->assertCreated()->json('codigo');
    }

    public function test_se_crea_una_sala_y_quien_la_crea_es_el_anfitrion(): void
    {
        $this->actingAs($this->ana)->postJson('/comunidad/salas', ['clave' => 'tmdb-pelicula-27205', 'titulo' => 'Origen'])
            ->assertCreated()->assertJsonPath('soy_anfitrion', true)->assertJsonPath('clave', 'tmdb-pelicula-27205')
            ->assertJsonPath('miembros.0.name', 'Ana')->assertJsonPath('estado.pausado', true)->assertJsonPath('estado.tiempo', 0);
        $this->actingAs($this->ana)->postJson('/comunidad/salas', ['clave' => 'mala', 'titulo' => 'x'])->assertUnprocessable();
        $this->actingAs($this->ana)->postJson('/comunidad/salas', ['clave' => 'tmdb-pelicula-1'])->assertUnprocessable();
        auth()->logout();
        $this->postJson('/comunidad/salas', ['clave' => 'tmdb-pelicula-1', 'titulo' => 'x'])->assertUnauthorized();
    }

    public function test_solo_los_amigos_del_anfitrion_entran_y_repetirlo_no_duplica(): void
    {
        $codigo = $this->sala();
        $this->actingAs($this->carla)->postJson("/comunidad/salas/{$codigo}/unirse")->assertForbidden();
        $this->actingAs($this->carla)->getJson("/comunidad/salas/{$codigo}")->assertNotFound();

        $this->actingAs($this->beto)->postJson("/comunidad/salas/{$codigo}/unirse")->assertOk()->assertJsonPath('soy_anfitrion', false)->assertJsonCount(2, 'miembros');
        $this->actingAs($this->beto)->postJson("/comunidad/salas/{$codigo}/unirse")->assertOk()->assertJsonCount(2, 'miembros');
        $this->actingAs($this->beto)->postJson('/comunidad/salas/noexiste1/unirse')->assertNotFound();
        $this->actingAs($this->beto)->postJson('/comunidad/salas/ZZ/unirse')->assertNotFound();
    }

    public function test_solo_el_anfitrion_marca_la_posicion_y_todos_la_ven(): void
    {
        $codigo = $this->sala();
        $this->actingAs($this->beto)->postJson("/comunidad/salas/{$codigo}/unirse")->assertOk();

        $this->actingAs($this->beto)->putJson("/comunidad/salas/{$codigo}/estado", ['tiempo' => 99, 'pausado' => false])->assertForbidden();
        $this->actingAs($this->ana)->putJson("/comunidad/salas/{$codigo}/estado", ['tiempo' => 120.456, 'pausado' => false])->assertOk();

        $estado = $this->actingAs($this->beto)->getJson("/comunidad/salas/{$codigo}")->assertOk()->json('estado');
        $this->assertSame(120.46, $estado['tiempo']);
        $this->assertFalse($estado['pausado']);
        $this->assertGreaterThanOrEqual($estado['actualizado'], $estado['ahora']);
        foreach ([['tiempo' => -1, 'pausado' => true], ['tiempo' => 90000, 'pausado' => true], ['tiempo' => 'x', 'pausado' => true], ['tiempo' => 5]] as $malo) {
            $this->actingAs($this->ana)->putJson("/comunidad/salas/{$codigo}/estado", $malo)->assertUnprocessable();
        }
    }

    public function test_el_chat_es_solo_para_miembros_y_se_lee_desde_el_ultimo_mensaje(): void
    {
        $codigo = $this->sala();
        $this->actingAs($this->beto)->postJson("/comunidad/salas/{$codigo}/unirse")->assertOk();
        $this->actingAs($this->carla)->postJson("/comunidad/salas/{$codigo}/mensajes", ['texto' => 'hola'])->assertNotFound();

        $this->actingAs($this->beto)->postJson("/comunidad/salas/{$codigo}/mensajes", ['texto' => '  Hola  '])->assertCreated();
        $this->actingAs($this->ana)->postJson("/comunidad/salas/{$codigo}/mensajes", ['texto' => 'Buenas'])->assertCreated();
        $this->actingAs($this->ana)->getJson("/comunidad/salas/{$codigo}")->assertJsonCount(2, 'mensajes')->assertJsonPath('mensajes.0.texto', 'Hola')->assertJsonPath('mensajes.0.nombre', 'Beto');
        $this->actingAs($this->ana)->getJson("/comunidad/salas/{$codigo}?desde=1")->assertJsonCount(1, 'mensajes')->assertJsonPath('mensajes.0.texto', 'Buenas');
        $this->actingAs($this->ana)->postJson("/comunidad/salas/{$codigo}/mensajes", ['texto' => str_repeat('a', 301)])->assertUnprocessable();
        $this->actingAs($this->ana)->postJson("/comunidad/salas/{$codigo}/mensajes", ['texto' => '   '])->assertUnprocessable();
    }

    public function test_solo_se_guardan_los_ultimos_cien_mensajes(): void
    {
        $this->withoutMiddleware(ThrottleRequests::class);
        $codigo = $this->sala();
        foreach (range(1, 103) as $n) {
            $this->actingAs($this->ana)->postJson("/comunidad/salas/{$codigo}/mensajes", ['texto' => "m{$n}"])->assertCreated();
        }
        $mensajes = $this->actingAs($this->ana)->getJson("/comunidad/salas/{$codigo}")->json('mensajes');
        $this->assertCount(100, $mensajes);
        $this->assertSame('m4', $mensajes[0]['texto']);
    }

    public function test_invitar_avisa_solo_a_un_amigo_y_solo_lo_hace_el_anfitrion(): void
    {
        $codigo = $this->sala();
        $this->actingAs($this->ana)->postJson("/comunidad/salas/{$codigo}/invitar", ['amigo_id' => $this->beto->id])->assertCreated();
        $this->actingAs($this->beto)->getJson('/comunidad/notificaciones')->assertJsonPath('notificaciones.0.tipo', 'sala')
            ->assertJsonPath('notificaciones.0.clave', $codigo)->assertJsonPath('notificaciones.0.titulo', 'Origen')->assertJsonPath('notificaciones.0.actor.name', 'Ana');
        $this->actingAs($this->ana)->postJson("/comunidad/salas/{$codigo}/invitar", ['amigo_id' => $this->carla->id])->assertForbidden();
        $this->actingAs($this->beto)->postJson("/comunidad/salas/{$codigo}/invitar", ['amigo_id' => $this->ana->id])->assertForbidden();
        $this->actingAs($this->ana)->postJson("/comunidad/salas/{$codigo}/invitar", ['amigo_id' => 99999])->assertUnprocessable();
        $this->assertSame(1, DB::table('notificaciones')->where('tipo', 'sala')->count());
    }

    public function test_salir_quita_a_la_persona_y_si_sale_el_anfitrion_la_sala_se_cierra(): void
    {
        $codigo = $this->sala();
        $this->actingAs($this->beto)->postJson("/comunidad/salas/{$codigo}/unirse")->assertOk();

        $this->actingAs($this->beto)->deleteJson("/comunidad/salas/{$codigo}/miembros/yo")->assertOk();
        $this->actingAs($this->beto)->getJson("/comunidad/salas/{$codigo}")->assertNotFound();
        $this->actingAs($this->ana)->getJson("/comunidad/salas/{$codigo}")->assertOk()->assertJsonCount(1, 'miembros');

        $this->actingAs($this->beto)->postJson("/comunidad/salas/{$codigo}/unirse")->assertOk();
        $this->actingAs($this->ana)->deleteJson("/comunidad/salas/{$codigo}/miembros/yo")->assertOk();
        $this->actingAs($this->beto)->getJson("/comunidad/salas/{$codigo}")->assertNotFound()->assertJsonPath('message', 'La sala ya no existe.');
        $this->assertNull(Cache::get("sala:{$codigo}"));
    }

    public function test_la_sala_tiene_un_maximo_de_diez_personas(): void
    {
        $codigo = $this->sala();
        foreach (User::factory()->count(9)->create() as $amigo) {
            $this->actingAs($this->ana)->putJson("/comunidad/usuarios/{$amigo->id}/seguir")->assertOk();
            $this->actingAs($amigo)->putJson("/comunidad/usuarios/{$this->ana->id}/seguir")->assertOk();
            $this->actingAs($amigo)->postJson("/comunidad/salas/{$codigo}/unirse")->assertOk();
        }
        $this->actingAs($this->beto)->postJson("/comunidad/salas/{$codigo}/unirse")->assertUnprocessable();
    }

    public function test_el_polling_no_agota_el_chat_las_invitaciones_ni_las_notificaciones(): void
    {
        $codigo = $this->sala();
        $this->actingAs($this->beto)->postJson("/comunidad/salas/{$codigo}/unirse")->assertOk();
        $this->actingAs($this->ana);
        $this->freezeTime();

        // Un minuto de reproducción: una consulta y una actualización cada dos segundos.
        foreach (range(1, 30) as $n) {
            $this->getJson("/comunidad/salas/{$codigo}")->assertOk();
            $this->putJson("/comunidad/salas/{$codigo}/estado", ['tiempo' => $n * 2, 'pausado' => false])->assertOk();
            $this->getJson('/comunidad/notificaciones')->assertOk();
        }

        $this->getJson('/comunidad/amigos')->assertOk();
        $this->postJson("/comunidad/salas/{$codigo}/mensajes", ['texto' => 'Seguimos conectados'])->assertCreated();
        $this->postJson("/comunidad/salas/{$codigo}/invitar", ['amigo_id' => $this->beto->id])->assertCreated();
        $this->postJson('/comunidad/notificaciones/leidas')->assertOk();
        $this->sala();
        $this->deleteJson("/comunidad/salas/{$codigo}/miembros/yo")->assertOk();
    }

    public static function operacionesLimitadas(): array
    {
        return [
            'crear' => ['POST', '', 10, ['clave' => 'tmdb-pelicula-27205', 'titulo' => 'Origen'], 201],
            'unirse' => ['POST', '/unirse', 30, [], 200],
            'consultar' => ['GET', '', 120, [], 200],
            'sincronizar' => ['PUT', '/estado', 120, ['tiempo' => 25, 'pausado' => false], 200],
            'chat' => ['POST', '/mensajes', 30, ['texto' => 'Hola'], 201],
            'invitar' => ['POST', '/invitar', 20, [], 201],
            'salir' => ['DELETE', '/miembros/yo', 30, [], 200],
        ];
    }

    #[DataProvider('operacionesLimitadas')]
    public function test_cada_operacion_conserva_su_limite_y_se_recupera_al_minuto(string $metodo, string $sufijo, int $limite, array $datos, int $estado): void
    {
        $this->freezeTime();
        $codigo = $this->sala();
        $crear = $metodo === 'POST' && $sufijo === '';
        $ruta = $crear ? '/comunidad/salas' : "/comunidad/salas/{$codigo}{$sufijo}";
        if ($sufijo === '/invitar') {
            $datos = ['amigo_id' => $this->beto->id];
        }

        for ($n = $crear ? 1 : 0; $n < $limite; $n++) {
            $this->json($metodo, $ruta, $datos)->assertStatus($metodo === 'DELETE' && $n > 0 ? 404 : $estado);
        }
        $this->json($metodo, $ruta, $datos)->assertTooManyRequests()->assertHeader('Retry-After');

        $this->travel(61)->seconds();
        $this->json($metodo, $ruta, $datos)->assertStatus($metodo === 'DELETE' ? 404 : $estado);
    }

    public function test_el_limite_del_chat_es_por_usuario_y_no_se_elude_cambiando_de_sala(): void
    {
        $codigo = $this->sala();
        $otroCodigo = $this->sala();
        $this->actingAs($this->beto)->postJson("/comunidad/salas/{$codigo}/unirse")->assertOk();
        $this->actingAs($this->ana);
        $this->freezeTime();
        foreach (range(1, 30) as $n) {
            $sala = $n % 2 === 0 ? $codigo : $otroCodigo;
            $this->postJson("/comunidad/salas/{$sala}/mensajes", ['texto' => "Mensaje {$n}"])->assertCreated();
        }
        $this->postJson("/comunidad/salas/{$codigo}/mensajes", ['texto' => 'De más'])->assertTooManyRequests();
        $this->postJson("/comunidad/salas/{$otroCodigo}/mensajes", ['texto' => 'De más'])->assertTooManyRequests();
        $this->getJson("/comunidad/salas/{$codigo}")->assertOk();
        $this->actingAs($this->beto)->postJson("/comunidad/salas/{$codigo}/mensajes", ['texto' => 'Mi contador es independiente'])->assertCreated();
    }

    public function test_agotar_las_notificaciones_no_impide_entrar_invitar_ni_marcar_avisos(): void
    {
        $codigo = $this->sala();
        $this->postJson("/comunidad/salas/{$codigo}/invitar", ['amigo_id' => $this->beto->id])->assertCreated();
        $aviso = DB::table('notificaciones')->where('tipo', 'sala')->value('id');
        $this->actingAs($this->beto);
        $this->freezeTime();

        foreach (range(1, 60) as $n) {
            $this->getJson('/comunidad/notificaciones')->assertOk();
            $this->getJson('/comunidad/amigos')->assertOk();
        }
        $this->getJson('/comunidad/notificaciones')->assertTooManyRequests();
        $this->getJson('/comunidad/amigos')->assertTooManyRequests();
        $this->patchJson("/comunidad/notificaciones/{$aviso}/leida")->assertOk();
        $this->postJson('/comunidad/notificaciones/leidas')->assertOk();
        $this->postJson("/comunidad/salas/{$codigo}/unirse")->assertOk();
        $this->postJson('/comunidad/recomendaciones', ['clave' => 'tmdb-pelicula-27205', 'titulo' => 'Origen', 'amigo_id' => $this->ana->id])->assertCreated();
        $this->sala();
        $this->postJson("/comunidad/salas/{$codigo}/invitar", ['amigo_id' => $this->beto->id])->assertCreated();
    }

    public function test_las_operaciones_requieren_sesion_y_los_rechazos_liberan_el_cerrojo(): void
    {
        $codigo = $this->sala();
        auth()->logout();
        foreach (self::operacionesLimitadas() as [$metodo, $sufijo, $limite, $datos]) {
            $ruta = $metodo === 'POST' && $sufijo === '' ? '/comunidad/salas' : "/comunidad/salas/{$codigo}{$sufijo}";
            $this->json($metodo, $ruta, $datos)->assertUnauthorized();
        }

        $this->actingAs($this->carla)->postJson("/comunidad/salas/{$codigo}/unirse")->assertForbidden();
        $this->putJson("/comunidad/salas/{$codigo}/estado", ['tiempo' => 90, 'pausado' => false])->assertForbidden();
        $this->postJson("/comunidad/salas/{$codigo}/mensajes", ['texto' => 'Ajeno'])->assertNotFound();
        $this->deleteJson("/comunidad/salas/{$codigo}/miembros/yo")->assertNotFound();
        $this->actingAs($this->ana)->getJson("/comunidad/salas/{$codigo}")->assertOk()
            ->assertJsonCount(1, 'miembros')->assertJsonCount(0, 'mensajes')->assertJsonPath('estado.tiempo', 0);
        $this->putJson("/comunidad/salas/{$codigo}/estado", ['tiempo' => 15, 'pausado' => false])->assertOk();
        $this->actingAs($this->beto)->postJson("/comunidad/salas/{$codigo}/unirse")->assertOk();
    }

    public function test_la_sala_caduca_a_las_seis_horas_y_la_actividad_renueva_el_plazo(): void
    {
        $this->freezeTime();
        $codigo = $this->sala();
        $this->travel(5)->hours();
        $this->postJson("/comunidad/salas/{$codigo}/mensajes", ['texto' => 'Seguimos aquí'])->assertCreated();
        $this->travel(5)->hours();
        $this->getJson("/comunidad/salas/{$codigo}")->assertOk()->assertJsonPath('mensajes.0.texto', 'Seguimos aquí');
        $this->travel(61)->minutes();
        $this->getJson("/comunidad/salas/{$codigo}")->assertNotFound();
        $this->postJson("/comunidad/salas/{$codigo}/unirse")->assertNotFound();
        $this->assertNull(Cache::get("sala:{$codigo}"));
    }

    public static function almacenesPersistentes(): array
    {
        return ['base de datos' => ['database'], 'archivos' => ['file']];
    }

    #[DataProvider('almacenesPersistentes')]
    public function test_la_sala_persiste_y_un_cerrojo_ocupado_no_pierde_cambios(string $almacen): void
    {
        $directorio = storage_path('framework/testing/salas-'.bin2hex(random_bytes(8)));
        config([
            'cache.default' => $almacen,
            'cache.stores.file.path' => $directorio.'/datos',
            'cache.stores.file.lock_path' => $directorio.'/cerrojos',
        ]);
        $cerrojo = null;
        try {
            $codigo = $this->sala();
            Cache::purge($almacen);
            $this->actingAs($this->beto)->postJson("/comunidad/salas/{$codigo}/unirse")->assertOk();
            $this->actingAs($this->ana)->putJson("/comunidad/salas/{$codigo}/estado", ['tiempo' => 42, 'pausado' => false])->assertOk();
            Cache::purge($almacen);
            $this->actingAs($this->beto)->getJson("/comunidad/salas/{$codigo}")->assertOk()
                ->assertJsonCount(2, 'miembros')->assertJsonPath('estado.tiempo', 42)->assertJsonPath('estado.pausado', false);

            $cerrojo = Cache::lock("sala:{$codigo}:cerrojo", 10);
            $this->assertTrue($cerrojo->get());
            $this->postJson("/comunidad/salas/{$codigo}/mensajes", ['texto' => 'No se debe guardar'])->assertStatus(503)->assertHeader('Retry-After', '1');
            $this->getJson("/comunidad/salas/{$codigo}")->assertOk()->assertJsonCount(0, 'mensajes');
            $this->assertFalse(Cache::lock("sala:{$codigo}:cerrojo", 10)->get());
            $cerrojo->release();

            $this->postJson("/comunidad/salas/{$codigo}/mensajes", ['texto' => 'Ahora sí'])->assertCreated();
            $this->actingAs($this->ana)->deleteJson("/comunidad/salas/{$codigo}/miembros/yo")->assertOk();
            Cache::purge($almacen);
            $this->actingAs($this->beto)->getJson("/comunidad/salas/{$codigo}")->assertNotFound();
        } finally {
            $cerrojo?->release();
            Cache::purge($almacen);
            if ($almacen === 'file') {
                (new Filesystem)->deleteDirectory($directorio);
            }
        }
    }
}
