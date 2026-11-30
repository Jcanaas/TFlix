<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class PerfilesTest extends TestCase
{
    use RefreshDatabase;

    private const GIF = 'R0lGODlhAQABAIAAAAAAAP///yH5BAEAAAAALAAAAAABAAEAAAIBRAA7';

    private const PNG = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg==';

    /** Imagen real de 1×1 (sin depender de GD); «relleno» la engorda hasta el tamaño pedido en KB. */
    private function imagen(string $nombre, string $base64, int $relleno = 0): UploadedFile
    {
        return UploadedFile::fake()->createWithContent($nombre, base64_decode($base64).str_repeat("\0", $relleno * 1024));
    }

    private function elemento(string $clave = 'tmdb-pelicula-27205'): array
    {
        return ['clave' => $clave, 'titulo' => 'Origen', 'poster' => '/abc.jpg', 'fecha_estreno' => '2010-07-16'];
    }

    public function test_el_directorio_exige_sesion(): void
    {
        $this->getJson('/comunidad/directorio')->assertUnauthorized();
    }

    public function test_el_directorio_lista_a_todos_ordenados_y_marca_a_quien_sigo(): void
    {
        $yo = User::factory()->create(['name' => 'Carla']);
        $ana = User::factory()->create(['name' => 'Ana']);
        User::factory()->create(['name' => 'Bruno']);
        $this->actingAs($yo)->putJson("/comunidad/usuarios/{$ana->id}/seguir")->assertOk();

        $respuesta = $this->actingAs($yo)->getJson('/comunidad/directorio')->assertOk()
            ->assertJsonPath('total', 3)->assertJsonPath('pagina', 1)->assertJsonPath('paginas', 1);

        $this->assertSame(['Ana', 'Bruno', 'Carla'], array_column($respuesta->json('usuarios'), 'name'));
        $this->assertSame([true, false, false], array_column($respuesta->json('usuarios'), 'siguiendo'));
        $this->assertSame([false, false, true], array_column($respuesta->json('usuarios'), 'es_yo'));
        $this->assertArrayNotHasKey('email', $respuesta->json('usuarios.0'));
    }

    public function test_el_directorio_filtra_por_nombre_y_pagina(): void
    {
        $yo = User::factory()->create(['name' => 'Yo']);
        User::factory()->count(25)->sequence(fn ($s) => ['name' => sprintf('Persona %02d', $s->index)])->create();
        User::factory()->create(['name' => 'Zoe']);

        $this->actingAs($yo)->getJson('/comunidad/directorio?q=zo')->assertOk()
            ->assertJsonPath('total', 1)->assertJsonPath('usuarios.0.name', 'Zoe');
        $segunda = $this->actingAs($yo)->getJson('/comunidad/directorio?pagina=2')->assertOk()
            ->assertJsonPath('total', 27)->assertJsonPath('paginas', 2);
        $this->assertCount(3, $segunda->json('usuarios'));
    }

    public function test_editar_perfil_con_foto_gif_banner_y_estado(): void
    {
        Storage::fake('local');
        $ana = User::factory()->create(['name' => 'Ana']);

        $respuesta = $this->actingAs($ana)->post('/comunidad/perfil', [
            'estado' => '  Viendo Monster  ',
            'avatar' => $this->imagen('yo.gif', self::GIF),
            'banner' => $this->imagen('fondo.png', self::PNG),
        ], ['Accept' => 'application/json'])->assertOk()
            ->assertJsonPath('usuario.estado', 'Viendo Monster')
            ->assertJsonMissingPath('usuario.avatar');

        $avatar = $respuesta->json('usuario.avatar_url');
        $this->assertMatchesRegularExpression('#^/comunidad/imagenes/[A-Za-z0-9]{40}\.gif$#', $avatar);
        Storage::disk('local')->assertExists('perfiles/'.basename($avatar));
        $this->get($avatar)->assertOk()->assertHeader('X-Content-Type-Options', 'nosniff');

        // Cambiar la foto borra la anterior; quitarla la deja en null.
        $this->post('/comunidad/perfil', ['avatar' => $this->imagen('otra.png', self::PNG)], ['Accept' => 'application/json'])->assertOk();
        Storage::disk('local')->assertMissing('perfiles/'.basename($avatar));
        $this->post('/comunidad/perfil', ['quitar_avatar' => '1', 'quitar_banner' => '1'], ['Accept' => 'application/json'])
            ->assertOk()->assertJsonPath('usuario.avatar_url', null)->assertJsonPath('usuario.banner_url', null);
        $this->assertSame([], Storage::disk('local')->files('perfiles'));
    }

    public function test_la_altura_del_banner_se_guarda_se_ve_en_el_perfil_y_se_valida(): void
    {
        $ana = User::factory()->create(['name' => 'Ana']);
        $this->getJson("/comunidad/usuarios/{$ana->id}")->assertJsonPath('perfil.banner_alto', null);

        $this->actingAs($ana)->postJson('/comunidad/perfil', ['banner_alto' => 52])->assertOk()->assertJsonPath('usuario.banner_alto', 52);
        auth()->logout();
        $this->getJson("/comunidad/usuarios/{$ana->id}")->assertJsonPath('perfil.banner_alto', 52);   // lo ve cualquiera

        foreach ([19, 61, 'alto', 30.5, -4] as $malo) {
            $this->actingAs($ana)->postJson('/comunidad/perfil', ['banner_alto' => $malo])->assertUnprocessable();
        }
        foreach ([20, 60] as $limite) {
            $this->actingAs($ana)->postJson('/comunidad/perfil', ['banner_alto' => $limite])->assertOk()->assertJsonPath('usuario.banner_alto', $limite);
        }
        $this->actingAs($ana)->postJson('/comunidad/perfil', ['estado' => 'Hola'])->assertOk()->assertJsonPath('usuario.banner_alto', 60);   // no tocar la altura la conserva
        $this->actingAs($ana)->postJson('/comunidad/perfil', ['banner_alto' => null])->assertOk()->assertJsonPath('usuario.banner_alto', null);
    }

    public function test_rechaza_archivos_que_no_son_imagen_o_demasiado_grandes(): void
    {
        Storage::fake('local');
        $this->actingAs(User::factory()->create());

        $this->post('/comunidad/perfil', ['avatar' => UploadedFile::fake()->createWithContent('x.svg', '<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>')], ['Accept' => 'application/json'])->assertUnprocessable();
        $this->post('/comunidad/perfil', ['avatar' => UploadedFile::fake()->createWithContent('x.gif', '<?php echo 1;')], ['Accept' => 'application/json'])->assertUnprocessable();
        $this->post('/comunidad/perfil', ['avatar' => $this->imagen('x.png', self::PNG, 6 * 1024)], ['Accept' => 'application/json'])->assertUnprocessable();
        $this->post('/comunidad/perfil', ['estado' => str_repeat('a', 141)], ['Accept' => 'application/json'])->assertUnprocessable();
        $this->get('/comunidad/imagenes/'.str_repeat('a', 40).'.png')->assertNotFound();
        $this->get('/comunidad/imagenes/..%2F.env')->assertNotFound();
    }

    public function test_seguir_y_amigos_mutuos(): void
    {
        [$ana, $beto, $carla] = User::factory()->count(3)->create();

        $this->actingAs($ana)->putJson("/comunidad/usuarios/{$beto->id}/seguir")->assertOk();
        $this->putJson("/comunidad/usuarios/{$beto->id}/seguir")->assertOk();   // idempotente
        $this->putJson("/comunidad/usuarios/{$ana->id}/seguir")->assertUnprocessable();
        $this->putJson('/comunidad/usuarios/9999/seguir')->assertNotFound();
        $this->getJson("/comunidad/usuarios/{$beto->id}")
            ->assertJsonPath('perfil.relacion.lo_sigo', true)->assertJsonPath('perfil.relacion.me_sigue', false)
            ->assertJsonCount(1, 'perfil.seguidores')->assertJsonCount(0, 'perfil.amigos');

        $this->actingAs($beto)->putJson("/comunidad/usuarios/{$ana->id}/seguir")->assertOk();
        $this->actingAs($carla)->putJson("/comunidad/usuarios/{$ana->id}/seguir")->assertOk();
        $perfil = $this->getJson("/comunidad/usuarios/{$ana->id}")->assertOk()
            ->assertJsonCount(2, 'perfil.seguidores')->assertJsonCount(1, 'perfil.siguiendo')
            ->assertJsonPath('perfil.amigos.0.id', $beto->id)->assertJsonCount(1, 'perfil.amigos')
            ->assertJsonPath('perfil.relacion.lo_sigo', true)->assertJsonPath('perfil.relacion.propio', false);
        $this->assertStringNotContainsString($ana->email, $perfil->getContent());

        $this->actingAs($beto)->deleteJson("/comunidad/usuarios/{$ana->id}/seguir")->assertOk();
        $this->getJson("/comunidad/usuarios/{$ana->id}")->assertJsonCount(0, 'perfil.amigos');
    }

    public function test_perfil_publico_y_busqueda_sin_sesion(): void
    {
        $ana = User::factory()->create(['name' => 'Ana Torres', 'estado' => 'Hola']);
        User::factory()->create(['name' => 'Beto']);

        $this->getJson("/comunidad/usuarios/{$ana->id}")->assertOk()
            ->assertJsonPath('perfil.name', 'Ana Torres')->assertJsonPath('perfil.estado', 'Hola')
            ->assertJsonPath('perfil.relacion.lo_sigo', false)->assertJsonPath('perfil.listas.0.nombre', 'Mi lista');
        $this->getJson('/comunidad/usuarios?q=tor')->assertOk()->assertJsonCount(1, 'usuarios')->assertJsonMissingPath('usuarios.0.email');
        $this->getJson('/comunidad/usuarios?q=%25')->assertJsonCount(0, 'usuarios');   // el comodín se busca literal
        $this->getJson('/comunidad/usuarios?q=a')->assertJsonCount(0, 'usuarios');
        $this->getJson('/comunidad/usuarios/9999')->assertNotFound();
        $this->putJson("/comunidad/usuarios/{$ana->id}/seguir")->assertUnauthorized();
        $this->postJson('/comunidad/listas', ['nombre' => 'X'])->assertUnauthorized();
    }

    public function test_listas_crear_anadir_quitar_y_borrar(): void
    {
        [$ana, $beto] = User::factory()->count(2)->create();
        $this->actingAs($ana);

        $principal = $this->getJson('/comunidad/listas')->assertOk()->assertJsonCount(1, 'listas')->json('listas.0');
        $this->assertTrue($principal['principal']);
        $lista = $this->postJson('/comunidad/listas', ['nombre' => ' Favoritas de terror ', 'descripcion' => 'Miedo'])->assertCreated()->json('lista');
        $this->assertSame('Favoritas de terror', $lista['nombre']);

        $this->putJson("/comunidad/listas/{$lista['id']}/elementos", $this->elemento())->assertOk()
            ->assertJsonPath('lista.elementos.0.clave', 'tmdb-pelicula-27205')
            ->assertJsonPath('lista.elementos.0.catalogo', 'tmdb')->assertJsonPath('lista.elementos.0.tipo', 'pelicula')->assertJsonPath('lista.elementos.0.id', '27205');
        $this->putJson("/comunidad/listas/{$lista['id']}/elementos", $this->elemento())->assertJsonCount(1, 'lista.elementos');
        $this->putJson("/comunidad/listas/{$lista['id']}/elementos", [...$this->elemento('otra cosa')])->assertUnprocessable();
        $this->putJson("/comunidad/listas/{$lista['id']}/elementos", [...$this->elemento(), 'poster' => 'javascript:alert(1)'])->assertUnprocessable();
        $this->putJson("/comunidad/listas/{$principal['id']}/elementos", $this->elemento('anime-serie-7442'))->assertOk();

        $this->patchJson("/comunidad/listas/{$lista['id']}", ['nombre' => 'Terror'])->assertJsonPath('lista.nombre', 'Terror');
        $this->patchJson("/comunidad/listas/{$principal['id']}", ['nombre' => 'Otra'])->assertUnprocessable();
        $this->deleteJson("/comunidad/listas/{$principal['id']}")->assertUnprocessable();
        $this->deleteJson("/comunidad/listas/{$lista['id']}/elementos/tmdb-pelicula-27205")->assertJsonCount(0, 'lista.elementos');

        // Las listas de otro no se tocan.
        $this->actingAs($beto)->putJson("/comunidad/listas/{$lista['id']}/elementos", $this->elemento())->assertNotFound();
        $this->deleteJson("/comunidad/listas/{$lista['id']}")->assertNotFound();

        $this->actingAs($ana)->deleteJson("/comunidad/listas/{$lista['id']}")->assertOk();
        $this->getJson("/comunidad/usuarios/{$ana->id}")->assertJsonCount(1, 'perfil.listas')->assertJsonPath('perfil.listas.0.elementos.0.clave', 'anime-serie-7442');
    }

    public function test_importar_mi_lista_del_navegador(): void
    {
        $this->actingAs(User::factory()->create());

        $this->postJson('/comunidad/listas/principal/importar', ['elementos' => [
            $this->elemento(), $this->elemento('tmdb-serie-1399'), ['clave' => 'anime-pelicula-1', 'titulo' => 'Akira', 'poster' => 'https://media.kitsu.app/anime/1/poster.jpg'],
        ]])->assertOk()->assertJsonCount(3, 'listas.0.elementos');
        $this->postJson('/comunidad/listas/principal/importar', ['elementos' => [$this->elemento()]])->assertJsonCount(3, 'listas.0.elementos');
        $this->postJson('/comunidad/listas/principal/importar', ['elementos' => [['clave' => 'x', 'titulo' => 'Mal']]])->assertUnprocessable();
    }

    public function test_las_resenas_llevan_la_foto_del_autor_y_la_pantalla_de_perfil_sirve_la_app(): void
    {
        Storage::fake('local');
        $ana = User::factory()->create();
        $this->actingAs($ana)->post('/comunidad/perfil', ['avatar' => $this->imagen('a.png', self::PNG)], ['Accept' => 'application/json'])->assertOk();
        $this->putJson('/comunidad/peliculas/tmdb-pelicula-1/resena', ['titulo' => 'Bien', 'puntuacion' => 4, 'texto' => 'Me gustó'])->assertOk();

        $resena = $this->getJson('/comunidad/peliculas/tmdb-pelicula-1/resenas')->json('resenas.0');
        $this->assertStringStartsWith('/comunidad/imagenes/', $resena['usuario_avatar']);
        $this->assertArrayNotHasKey('avatar', $resena);

        $this->withoutVite()->get("/perfil/{$ana->id}")->assertOk()->assertSee('id="aplicacion-catalogo"', false);
    }
}
