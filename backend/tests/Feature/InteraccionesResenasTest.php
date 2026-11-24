<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class InteraccionesResenasTest extends TestCase
{
    use RefreshDatabase;

    private const CLAVE = 'tmdb-pelicula-27205';

    private function resenaDe(User $autor): int
    {
        $this->actingAs($autor)->putJson('/comunidad/peliculas/'.self::CLAVE.'/resena', ['titulo' => 'Genial', 'puntuacion' => 5, 'texto' => 'Muy buena'])->assertOk();

        return DB::table('resenas')->where('user_id', $autor->id)->value('id');
    }

    public function test_el_me_gusta_es_unico_y_se_puede_quitar(): void
    {
        $autor = User::factory()->create();
        $ana = User::factory()->create();
        $id = $this->resenaDe($autor);

        $this->actingAs($ana)->putJson("/comunidad/resenas/{$id}/me-gusta")->assertOk()->assertJson(['me_gusta' => 1, 'yo_me_gusta' => true]);
        $this->actingAs($ana)->putJson("/comunidad/resenas/{$id}/me-gusta")->assertOk()->assertJson(['me_gusta' => 1]);
        $this->actingAs($autor)->putJson("/comunidad/resenas/{$id}/me-gusta")->assertOk()->assertJson(['me_gusta' => 2]);
        $this->assertSame(2, DB::table('me_gusta')->where('resena_id', $id)->count());

        $this->actingAs($ana)->deleteJson("/comunidad/resenas/{$id}/me-gusta")->assertOk()->assertJson(['me_gusta' => 1, 'yo_me_gusta' => false]);
        $this->actingAs($ana)->deleteJson("/comunidad/resenas/{$id}/me-gusta")->assertOk()->assertJson(['me_gusta' => 1]);
    }

    public function test_la_lista_de_resenas_trae_contadores_y_si_me_gusta_a_quien_mira(): void
    {
        $autor = User::factory()->create();
        $ana = User::factory()->create();
        $id = $this->resenaDe($autor);
        $this->actingAs($ana)->putJson("/comunidad/resenas/{$id}/me-gusta")->assertOk();
        $this->actingAs($ana)->postJson("/comunidad/resenas/{$id}/comentarios", ['texto' => 'Opino igual'])->assertCreated();

        $this->actingAs($ana)->getJson('/comunidad/peliculas/'.self::CLAVE.'/resenas')
            ->assertJsonPath('resenas.0.me_gusta', 1)->assertJsonPath('resenas.0.yo_me_gusta', true)->assertJsonPath('resenas.0.comentarios', 1);
        $this->actingAs($autor)->getJson('/comunidad/peliculas/'.self::CLAVE.'/resenas')->assertJsonPath('resenas.0.yo_me_gusta', false);
        auth()->logout();
        $this->getJson('/comunidad/peliculas/'.self::CLAVE.'/resenas')->assertOk()->assertJsonPath('resenas.0.yo_me_gusta', false)->assertJsonPath('resenas.0.me_gusta', 1);
    }

    public function test_se_comenta_con_un_maximo_de_quinientos_caracteres(): void
    {
        $id = $this->resenaDe(User::factory()->create());
        $ana = User::factory()->create(['name' => 'Ana']);

        $this->actingAs($ana)->postJson("/comunidad/resenas/{$id}/comentarios", ['texto' => str_repeat('a', 500)])->assertCreated()->assertJsonPath('comentarios', 1);
        $this->actingAs($ana)->postJson("/comunidad/resenas/{$id}/comentarios", ['texto' => str_repeat('a', 501)])->assertUnprocessable();
        $this->actingAs($ana)->postJson("/comunidad/resenas/{$id}/comentarios", ['texto' => '   '])->assertUnprocessable();
        $this->actingAs($ana)->postJson("/comunidad/resenas/{$id}/comentarios", [])->assertUnprocessable();
        $this->assertSame(1, DB::table('comentarios')->count());

        $this->actingAs($ana)->postJson("/comunidad/resenas/{$id}/comentarios", ['texto' => '  Gracias  '])->assertCreated();
        $lista = $this->actingAs($ana)->getJson("/comunidad/resenas/{$id}/comentarios")->assertOk();
        $lista->assertJsonCount(2, 'comentarios')->assertJsonPath('comentarios.1.texto', 'Gracias')->assertJsonPath('comentarios.1.usuario.name', 'Ana')->assertJsonPath('comentarios.1.mio', true);
    }

    public function test_solo_el_autor_borra_su_comentario(): void
    {
        $id = $this->resenaDe($duenoResena = User::factory()->create());
        $ana = User::factory()->create();
        $beto = User::factory()->create();
        $comentario = $this->actingAs($ana)->postJson("/comunidad/resenas/{$id}/comentarios", ['texto' => 'Hola'])->json('id');

        $this->actingAs($beto)->deleteJson("/comunidad/comentarios/{$comentario}")->assertForbidden();
        $this->actingAs($duenoResena)->deleteJson("/comunidad/comentarios/{$comentario}")->assertForbidden();   // ni siquiera quien escribió la reseña
        $this->assertSame(1, DB::table('comentarios')->count());
        $this->actingAs($beto)->getJson("/comunidad/resenas/{$id}/comentarios")->assertJsonPath('comentarios.0.mio', false);

        $this->actingAs($ana)->deleteJson("/comunidad/comentarios/{$comentario}")->assertOk()->assertJsonPath('comentarios', 0);
        $this->assertSame(0, DB::table('comentarios')->count());
        $this->actingAs($ana)->deleteJson("/comunidad/comentarios/{$comentario}")->assertNotFound();
    }

    public function test_hace_falta_sesion_para_escribir_y_la_resena_debe_existir(): void
    {
        $id = $this->resenaDe(User::factory()->create());
        auth()->logout();
        $this->getJson("/comunidad/resenas/{$id}/comentarios")->assertOk();
        $this->postJson("/comunidad/resenas/{$id}/comentarios", ['texto' => 'x'])->assertUnauthorized();
        $this->putJson("/comunidad/resenas/{$id}/me-gusta")->assertUnauthorized();
        $this->deleteJson('/comunidad/comentarios/1')->assertUnauthorized();

        $this->actingAs(User::factory()->create());
        $this->getJson('/comunidad/resenas/99999/comentarios')->assertNotFound();
        $this->postJson('/comunidad/resenas/99999/comentarios', ['texto' => 'x'])->assertNotFound();
        $this->putJson('/comunidad/resenas/99999/me-gusta')->assertNotFound();
    }

    public function test_editar_la_resena_conserva_sus_comentarios_y_borrarla_los_elimina(): void
    {
        $autor = User::factory()->create();
        $ana = User::factory()->create();
        $id = $this->resenaDe($autor);
        $this->actingAs($ana)->postJson("/comunidad/resenas/{$id}/comentarios", ['texto' => 'Hola'])->assertCreated();
        $this->actingAs($ana)->putJson("/comunidad/resenas/{$id}/me-gusta")->assertOk();

        $this->assertSame($id, $this->resenaDe($autor), 'editar no cambia el identificador');
        $this->assertSame(1, DB::table('comentarios')->count());
        $this->assertSame(1, DB::table('me_gusta')->count());

        $this->actingAs($autor)->deleteJson('/comunidad/peliculas/'.self::CLAVE.'/resena')->assertOk();
        $this->assertSame(0, DB::table('comentarios')->count());
        $this->assertSame(0, DB::table('me_gusta')->count());
    }

    public function test_hay_un_tope_de_comentarios_por_resena(): void
    {
        $id = $this->resenaDe(User::factory()->create());
        $ana = User::factory()->create();
        DB::table('comentarios')->insert(array_map(fn () => ['resena_id' => $id, 'user_id' => $ana->id, 'texto' => 'x', 'created_at' => now(), 'updated_at' => now()], range(1, 300)));

        $this->actingAs($ana)->postJson("/comunidad/resenas/{$id}/comentarios", ['texto' => 'uno más'])->assertUnprocessable();
    }
}
