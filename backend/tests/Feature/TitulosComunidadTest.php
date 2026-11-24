<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class TitulosComunidadTest extends TestCase
{
    use RefreshDatabase;

    private const CLAVE = 'tmdb-pelicula-27205';

    public function test_el_perfil_devuelve_el_titulo_y_el_poster_de_cada_resena(): void
    {
        $beto = User::factory()->create(['name' => 'Beto']);
        $this->actingAs($beto)->putJson('/comunidad/peliculas/'.self::CLAVE.'/resena', ['titulo' => 'Genial', 'texto' => 'Sí', 'puntuacion' => 5, 'pelicula_titulo' => 'Origen', 'pelicula_poster' => '/o.jpg'])->assertOk();
        auth()->logout();
        $this->getJson("/comunidad/usuarios/{$beto->id}")->assertOk()
            ->assertJsonPath('perfil.resenas.0.pelicula_titulo', 'Origen')->assertJsonPath('perfil.resenas.0.pelicula_poster', '/o.jpg');
    }

    public function test_una_visita_por_hora_y_sesion_y_el_total_es_de_todos(): void
    {
        $ruta = '/comunidad/titulos/'.self::CLAVE.'/visita';
        $this->postJson($ruta)->assertOk()->assertJsonPath('visitas', 1)->assertJsonPath('resenas.total', 0)->assertJsonPath('resenas.media', null);
        $this->postJson($ruta)->assertJsonPath('visitas', 1);   // recargar no cuenta
        $this->postJson('/comunidad/titulos/tmdb-pelicula-1/visita')->assertJsonPath('visitas', 1);   // otro título, su propio contador

        $this->flushSession();
        $this->postJson($ruta)->assertJsonPath('visitas', 2);   // otra sesión
        $this->getJson('/comunidad/titulos/'.self::CLAVE.'/resumen')->assertJsonPath('visitas', 2);   // leer no cuenta
        $this->assertDatabaseHas('visitas', ['clave' => self::CLAVE, 'total' => 2]);
    }

    public function test_la_visita_vuelve_a_contar_pasada_la_hora_y_valida_la_clave(): void
    {
        $ruta = '/comunidad/titulos/'.self::CLAVE.'/visita';
        $this->postJson($ruta)->assertJsonPath('visitas', 1);
        $this->withSession(['visitas' => [self::CLAVE => time() - 3601]])->postJson($ruta)->assertJsonPath('visitas', 2);

        foreach (['otra-cosa', 'tmdb-pelicula-', 'tmdb-musica-1', 'tmdb-pelicula-'.str_repeat('1', 90)] as $mala) {
            $this->postJson("/comunidad/titulos/$mala/visita")->assertNotFound();
        }
        $this->assertDatabaseCount('visitas', 1);
    }

    public function test_el_resumen_trae_la_nota_de_la_comunidad_y_las_resenas_de_amigos(): void
    {
        [$ana, $beto, $carla, $dani] = User::factory()->count(4)->create();
        foreach ([[$ana, 5], [$beto, 4], [$carla, 2], [$dani, 3]] as [$usuario, $nota]) {
            $this->actingAs($usuario)->putJson('/comunidad/peliculas/'.self::CLAVE.'/resena', ['titulo' => 'T', 'texto' => 'X', 'puntuacion' => $nota])->assertOk();
        }
        // Ana y Beto se siguen mutuamente; Ana solo sigue a Carla (sin vuelta).
        $this->actingAs($ana)->putJson("/comunidad/usuarios/{$beto->id}/seguir");
        $this->actingAs($beto)->putJson("/comunidad/usuarios/{$ana->id}/seguir");
        $this->actingAs($ana)->putJson("/comunidad/usuarios/{$carla->id}/seguir");

        $this->actingAs($ana)->getJson('/comunidad/titulos/'.self::CLAVE.'/resumen')->assertOk()
            ->assertJsonPath('resenas.total', 4)->assertJsonPath('resenas.media', 3.5)
            ->assertJsonCount(1, 'amigos')->assertJsonPath('amigos.0.id', $beto->id)->assertJsonPath('amigos.0.puntuacion', 4);
        auth()->logout();
        $this->flushSession();
        $this->getJson('/comunidad/titulos/'.self::CLAVE.'/resumen')->assertJsonCount(0, 'amigos');
    }

    public function test_marcar_quitar_e_importar_vistos(): void
    {
        $ana = User::factory()->create();
        $this->putJson('/comunidad/vistos/'.self::CLAVE)->assertUnauthorized();
        $this->actingAs($ana);

        $this->putJson('/comunidad/vistos/'.self::CLAVE)->assertOk();
        $this->putJson('/comunidad/vistos/'.self::CLAVE)->assertOk();   // idempotente
        $this->putJson('/comunidad/vistos/tmdb-serie-1399', ['marca' => 'T1E3'])->assertOk();
        $this->putJson('/comunidad/vistos/tmdb-serie-1399', ['marca' => 'cualquiera'])->assertUnprocessable();
        $this->putJson('/comunidad/vistos/mala')->assertNotFound();
        $this->getJson('/comunidad/vistos')->assertJsonCount(2, 'vistos')->assertJsonFragment(['clave' => 'tmdb-serie-1399', 'marca' => 'T1E3']);

        $this->deleteJson('/comunidad/vistos/tmdb-serie-1399', ['marca' => 'T1E3'])->assertOk();
        $this->getJson('/comunidad/vistos')->assertJsonCount(1, 'vistos');

        $this->postJson('/comunidad/vistos/importar', ['vistos' => [['clave' => self::CLAVE, 'marca' => ''], ['clave' => 'anime-serie-1', 'marca' => 'T1E1']]])
            ->assertOk()->assertJsonCount(2, 'vistos');
        $this->postJson('/comunidad/vistos/importar', ['vistos' => [['clave' => 'x']]])->assertUnprocessable();
    }

    public function test_los_vistos_son_de_cada_usuario(): void
    {
        [$ana, $beto] = User::factory()->count(2)->create();
        $this->actingAs($ana)->putJson('/comunidad/vistos/'.self::CLAVE)->assertOk();
        $this->actingAs($beto)->getJson('/comunidad/vistos')->assertJsonCount(0, 'vistos');
        $this->deleteJson('/comunidad/vistos/'.self::CLAVE)->assertOk();
        $this->assertDatabaseCount('vistos', 1);
    }

    public function test_la_actividad_solo_trae_lo_de_amigos_mutuos(): void
    {
        [$ana, $beto, $carla] = User::factory()->count(3)->create();
        $this->actingAs($ana)->getJson('/comunidad/actividad')->assertOk()->assertJsonCount(0, 'actividad');

        $this->actingAs($ana)->putJson("/comunidad/usuarios/{$beto->id}/seguir");
        $this->actingAs($ana)->putJson("/comunidad/usuarios/{$carla->id}/seguir");
        $this->actingAs($beto)->putJson("/comunidad/usuarios/{$ana->id}/seguir");   // Beto es amigo; Carla solo la sigue Ana
        $this->actingAs($beto)->putJson('/comunidad/peliculas/'.self::CLAVE.'/resena', ['titulo' => 'Genial', 'texto' => 'Sí', 'puntuacion' => 5, 'pelicula_titulo' => 'Origen', 'pelicula_poster' => '/o.jpg'])->assertOk();
        $this->putJson('/comunidad/peliculas/tmdb-serie-1/resena', ['titulo' => 'Vieja', 'texto' => 'Sin título', 'puntuacion' => 3])->assertOk();
        $lista = $this->postJson('/comunidad/listas', ['nombre' => 'Terror'])->json('lista.id');
        $this->putJson("/comunidad/listas/$lista/elementos", ['clave' => 'tmdb-pelicula-9', 'titulo' => 'Alien', 'poster' => '/a.jpg'])->assertOk();
        $this->actingAs($carla)->putJson('/comunidad/peliculas/tmdb-pelicula-5/resena', ['titulo' => 'No amiga', 'texto' => 'X', 'puntuacion' => 1])->assertOk();

        $respuesta = $this->actingAs($ana)->getJson('/comunidad/actividad')->assertOk()->assertJsonCount(3, 'actividad');
        $tipos = array_column($respuesta->json('actividad'), 'tipo');
        $this->assertEqualsCanonicalizing(['resena', 'resena', 'lista'], $tipos);
        $this->assertNotContains($carla->id, array_column(array_column($respuesta->json('actividad'), 'usuario'), 'id'));
        $respuesta->assertJsonFragment(['titulo' => 'Origen', 'poster' => '/o.jpg', 'puntuacion' => 5])->assertJsonFragment(['titulo' => 'Alien', 'lista' => 'Terror']);
        $this->assertStringNotContainsString($beto->email, $respuesta->getContent());
    }

    public function test_la_resena_rechaza_un_poster_raro(): void
    {
        $this->actingAs(User::factory()->create())->putJson('/comunidad/peliculas/'.self::CLAVE.'/resena', ['titulo' => 'T', 'texto' => 'X', 'puntuacion' => 4, 'pelicula_poster' => 'javascript:alert(1)'])->assertUnprocessable();
    }
}
