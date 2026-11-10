<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class ComunidadTest extends TestCase
{
    use RefreshDatabase;

    public function test_registro_inicio_y_cierre_de_sesion(): void
    {
        $this->getJson('/comunidad/csrf')->assertOk()->assertJsonStructure(['csrf_token']);
        $this->postJson('/comunidad/registro', [
            'name' => 'Ana', 'email' => 'ana@example.com',
            'password' => 'secreto123', 'password_confirmation' => 'secreto123',
        ])->assertCreated()->assertJsonPath('usuario.name', 'Ana')->assertJsonMissingPath('usuario.password');
        $usuario = User::where('email', 'ana@example.com')->firstOrFail();
        $this->assertTrue(Hash::check('secreto123', $usuario->password));
        $this->getJson('/comunidad/usuario')->assertJsonPath('usuario.id', $usuario->id);
        $this->postJson('/comunidad/cierre')->assertOk();
        $this->getJson('/comunidad/usuario')->assertJsonPath('usuario', null);
        $this->postJson('/comunidad/inicio', ['email' => 'ana@example.com', 'password' => 'incorrecta'])->assertUnprocessable();
        $this->postJson('/comunidad/inicio', ['email' => 'ana@example.com', 'password' => 'secreto123'])->assertOk()->assertJsonPath('usuario.id', $usuario->id);
    }

    public function test_validacion_registro_y_autenticacion_obligatoria(): void
    {
        User::factory()->create(['email' => 'ana@example.com']);
        $this->postJson('/comunidad/registro', ['name' => '', 'email' => 'ana@example.com', 'password' => 'corta'])
            ->assertUnprocessable()->assertJsonValidationErrors(['name', 'email', 'password']);
        $this->putJson('/comunidad/peliculas/42/resena', [])->assertUnauthorized();
        $this->deleteJson('/comunidad/peliculas/42/resena')->assertUnauthorized();
        $this->getJson('/comunidad/favoritos')->assertUnauthorized();
        $this->putJson('/comunidad/favoritos/42', [])->assertUnauthorized();
        $this->deleteJson('/comunidad/favoritos/42')->assertUnauthorized();
        $this->postJson('/comunidad/cierre')->assertUnauthorized();
    }

    public function test_resenas_publicas_editables_y_eliminables_solo_por_su_autor(): void
    {
        $ana = User::factory()->create();
        $luis = User::factory()->create();
        $this->actingAs($ana)->putJson('/comunidad/peliculas/42/resena', ['titulo' => 'Película', 'puntuacion' => 5, 'texto' => 'Muy buena'])->assertOk();
        $this->actingAs($luis)->getJson('/comunidad/peliculas/42/resenas')->assertOk()->assertJsonPath('resenas.0.usuario_nombre', $ana->name)->assertJsonMissing(['email' => $ana->email]);
        $this->deleteJson('/comunidad/peliculas/42/resena')->assertOk();
        $this->assertDatabaseCount('resenas', 1);
        $this->putJson('/comunidad/peliculas/42/resena', ['titulo' => 'Película', 'puntuacion' => 3, 'texto' => 'Otra opinión'])->assertOk();
        $this->actingAs($ana)->putJson('/comunidad/peliculas/42/resena', ['titulo' => 'Película', 'puntuacion' => 4, 'texto' => 'Actualizada'])->assertOk();
        $this->assertDatabaseCount('resenas', 2);
        $this->getJson('/comunidad/peliculas/otra/resenas')->assertExactJson(['resenas' => []]);
        $this->putJson('/comunidad/peliculas/42/resena', ['titulo' => '', 'puntuacion' => 6, 'texto' => ''])->assertUnprocessable()->assertJsonValidationErrors(['titulo', 'puntuacion', 'texto']);
        $this->deleteJson('/comunidad/peliculas/42/resena')->assertOk();
        $this->assertDatabaseCount('resenas', 1);
        $this->assertDatabaseHas('resenas', ['user_id' => $luis->id]);
    }

    public function test_favoritos_privados_idempotentes_y_validacion(): void
    {
        $ana = User::factory()->create();
        $luis = User::factory()->create();
        $this->actingAs($ana)->putJson('/comunidad/favoritos/42', ['titulo' => 'Primero'])->assertOk();
        $this->putJson('/comunidad/favoritos/42', ['titulo' => 'Segundo'])->assertOk()->assertJsonPath('favorito.titulo', 'Segundo');
        $this->assertDatabaseCount('favoritos', 1);
        $this->putJson('/comunidad/favoritos/43', [])->assertUnprocessable()->assertJsonValidationErrors(['titulo']);
        $this->actingAs($luis)->getJson('/comunidad/favoritos')->assertExactJson(['favoritos' => []]);
        $this->deleteJson('/comunidad/favoritos/42')->assertOk();
        $this->assertDatabaseCount('favoritos', 1);
        $this->actingAs($ana)->deleteJson('/comunidad/favoritos/42')->assertOk();
        $this->assertDatabaseCount('favoritos', 0);
    }

    public function test_identificador_y_limite_de_intentos(): void
    {
        $this->getJson('/comunidad/peliculas/'.str_repeat('a', 101).'/resenas')->assertNotFound();
        for ($i = 0; $i < 5; $i++) {
            $this->postJson('/comunidad/inicio', ['email' => 'nadie@example.com', 'password' => 'incorrecta'])->assertUnprocessable();
        }
        $this->postJson('/comunidad/inicio', ['email' => 'nadie@example.com', 'password' => 'incorrecta'])->assertTooManyRequests();
    }
}
