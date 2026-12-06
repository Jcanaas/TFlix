<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class AsistenteTest extends TestCase
{
    use RefreshDatabase;

    private function mensaje(string $texto = '¿Qué me recomiendas?'): array
    {
        return ['mensajes' => [['rol' => 'user', 'texto' => $texto]]];
    }

    public function test_el_asistente_exige_sesion(): void
    {
        Http::fake();

        $this->postJson('/comunidad/asistente', $this->mensaje())->assertUnauthorized();
        Http::assertNothingSent();
    }

    public function test_reenvia_la_conversacion_con_la_clave_en_cabecera_y_devuelve_la_respuesta(): void
    {
        config(['services.nim.key' => 'nvapi-clave-de-prueba', 'services.nim.url' => 'https://nim.example/v1', 'services.nim.modelo' => 'modelo/prueba']);
        $cuerpo = ['choices' => [['message' => ['content' => '  Prueba Origen.  ']]]];
        Http::fake(['nim.example/*' => Http::response($cuerpo)]);

        $this->actingAs(User::factory()->create())->postJson('/comunidad/asistente', $this->mensaje())
            ->assertOk()->assertJsonPath('respuesta', 'Prueba Origen.')
            ->assertJsonMissing(['nvapi-clave-de-prueba']);

        Http::assertSent(function (Request $p): bool {
            return $p->hasHeader('Authorization', 'Bearer nvapi-clave-de-prueba')
                && $p['model'] === 'modelo/prueba'
                && $p['messages'][0]['role'] === 'system'
                && $p['messages'][1] === ['role' => 'user', 'content' => '¿Qué me recomiendas?'];
        });
    }

    public function test_el_contexto_incluye_lista_reseñas_y_amigos_pero_no_desconocidos(): void
    {
        config(['services.nim.key' => 'k', 'services.nim.url' => 'https://nim.example/v1']);
        Http::fake(['nim.example/*' => Http::response(['choices' => [['message' => ['content' => 'ok']]]])]);
        $yo = User::factory()->create(['name' => 'Yo']);
        $amiga = User::factory()->create(['name' => 'Amiga', 'email' => 'amiga@example.com']);
        $extraña = User::factory()->create(['name' => 'Extraña']);
        $listaYo = \DB::table('listas')->insertGetId(['user_id' => $yo->id, 'nombre' => 'Mi lista', 'principal' => true, 'created_at' => now(), 'updated_at' => now()]);
        \DB::table('lista_elementos')->insert(['lista_id' => $listaYo, 'clave' => 'tmdb-pelicula-1', 'titulo' => 'Origen', 'created_at' => now(), 'updated_at' => now()]);
        \DB::table('resenas')->insert(['user_id' => $amiga->id, 'pelicula_id' => 'tmdb-pelicula-2', 'pelicula_titulo' => 'Interstellar', 'titulo' => 'x', 'puntuacion' => 5, 'texto' => 'x', 'created_at' => now(), 'updated_at' => now()]);
        \DB::table('resenas')->insert(['user_id' => $extraña->id, 'pelicula_id' => 'tmdb-pelicula-3', 'pelicula_titulo' => 'Secreta', 'titulo' => 'x', 'puntuacion' => 1, 'texto' => 'x', 'created_at' => now(), 'updated_at' => now()]);
        \DB::table('seguimientos')->insert([
            ['seguidor_id' => $yo->id, 'seguido_id' => $amiga->id, 'created_at' => now(), 'updated_at' => now()],
            ['seguidor_id' => $amiga->id, 'seguido_id' => $yo->id, 'created_at' => now(), 'updated_at' => now()],
            ['seguidor_id' => $extraña->id, 'seguido_id' => $yo->id, 'created_at' => now(), 'updated_at' => now()],
        ]);

        $this->actingAs($yo)->postJson('/comunidad/asistente', $this->mensaje())->assertOk();

        Http::assertSent(function (Request $p): bool {
            if (! str_contains($p->url(), 'nim.example')) {
                return false;
            }
            $sistema = $p['messages'][0]['content'];

            return str_contains($sistema, 'Origen') && str_contains($sistema, 'Interstellar') && str_contains($sistema, 'Amiga')
                && ! str_contains($sistema, 'Secreta') && ! str_contains($sistema, 'Extraña') && ! str_contains($sistema, 'amiga@example.com');
        });
    }

    public function test_el_contexto_incluye_estrenos_con_su_id_hasta_doce_meses(): void
    {
        config(['services.nim.key' => 'k', 'services.nim.url' => 'https://nim.example/v1', 'services.tmdb.key' => 'tmdb']);
        $dentro = now('Europe/Madrid')->addDays(3)->toDateString();
        $despues = now('Europe/Madrid')->addDays(30)->toDateString();
        $lejos = now('Europe/Madrid')->addDays(200)->toDateString();
        $muyLejos = now('Europe/Madrid')->addDays(400)->toDateString();
        Http::fake([
            'api.themoviedb.org/*' => Http::response(['results' => [
                ['id' => 11, 'title' => 'Estreno Semanal', 'release_date' => $dentro],
                ['id' => 12, 'title' => 'Estreno Proximo', 'release_date' => $despues],
                ['id' => 13, 'title' => 'Estreno Lejano', 'release_date' => $lejos],
                ['id' => 14, 'title' => 'Estreno Muy Lejano', 'release_date' => $muyLejos],
            ]]),
            'nim.example/*' => Http::response(['choices' => [['message' => ['content' => 'ok']]]]),
        ]);

        $this->actingAs(User::factory()->create())->postJson('/comunidad/asistente', $this->mensaje())->assertOk();

        Http::assertSent(function (Request $p): bool {
            if (! str_contains($p->url(), 'nim.example')) {
                return false;
            }
            $sistema = $p['messages'][0]['content'];

            return str_contains($sistema, 'Estreno Semanal [11]') && str_contains($sistema, 'Estreno Proximo [12]') && str_contains($sistema, 'Estreno Lejano [13]') && ! str_contains($sistema, 'Estreno Muy Lejano');
        });
    }

    public function test_la_respuesta_solo_conserva_fichas_de_ids_del_contexto(): void
    {
        config(['services.nim.key' => 'k', 'services.nim.url' => 'https://nim.example/v1', 'services.tmdb.key' => 'tmdb']);
        $dentro = now('Europe/Madrid')->addDays(3)->toDateString();
        Http::fake([
            'api.themoviedb.org/*' => Http::response(['results' => [['id' => 11, 'title' => 'Estreno Semanal', 'release_date' => $dentro]]]),
            'nim.example/*' => Http::response(['choices' => [['message' => ['content' => 'Mira [[ficha:pelicula:11|Estreno Semanal]], [[ficha:pelicula:999999|Inventada]] y [[ir:ajustes]] o [[ir:peliculas]].']]]]),
        ]);

        $this->actingAs(User::factory()->create())->postJson('/comunidad/asistente', $this->mensaje())
            ->assertOk()
            ->assertJsonPath('respuesta', 'Mira [[ficha:pelicula:11|Estreno Semanal]], Inventada y  o [[ir:peliculas]].');
    }

    public function test_valida_la_entrada_sin_llamar_al_servicio(): void
    {
        config(['services.nim.key' => 'k']);
        Http::fake();
        $usuario = User::factory()->create();

        $this->actingAs($usuario)->postJson('/comunidad/asistente', ['mensajes' => []])->assertStatus(422);
        $this->actingAs($usuario)->postJson('/comunidad/asistente', $this->mensaje(str_repeat('x', 1001)))->assertStatus(422);
        $this->actingAs($usuario)->postJson('/comunidad/asistente', ['mensajes' => [['rol' => 'system', 'texto' => 'hola']]])->assertStatus(422);
        Http::assertNothingSent();
    }

    public function test_sin_clave_responde_503_y_sin_respuesta_valida_502(): void
    {
        $usuario = User::factory()->create();
        config(['services.nim.key' => '']);
        Http::fake();
        $this->actingAs($usuario)->postJson('/comunidad/asistente', $this->mensaje())->assertStatus(503);
        Http::assertNothingSent();

        config(['services.nim.key' => 'k', 'services.nim.url' => 'https://nim.example/v1']);
        Http::fake(['nim.example/*' => Http::response(['error' => 'cuota'], 429)]);
        $this->actingAs($usuario)->postJson('/comunidad/asistente', $this->mensaje())->assertStatus(502);
    }
}
