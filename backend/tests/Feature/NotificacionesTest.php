<?php

namespace Tests\Feature;

use App\Models\User;
use App\Servicios\Avisos;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class NotificacionesTest extends TestCase
{
    use RefreshDatabase;

    private function amigos(): array
    {
        $ana = User::factory()->create(['name' => 'Ana']);
        $beto = User::factory()->create(['name' => 'Beto']);
        $this->actingAs($ana)->putJson("/comunidad/usuarios/{$beto->id}/seguir")->assertOk();
        $this->actingAs($beto)->putJson("/comunidad/usuarios/{$ana->id}/seguir")->assertOk();

        return [$ana, $beto];
    }

    private function resena(User $autor, string $clave = 'tmdb-pelicula-27205', string $titulo = 'Origen')
    {
        return $this->actingAs($autor)->putJson("/comunidad/peliculas/{$clave}/resena", ['titulo' => 'Genial', 'puntuacion' => 5, 'texto' => 'Muy buena', 'pelicula_titulo' => $titulo]);
    }

    public function test_seguir_avisa_al_seguido_una_sola_vez(): void
    {
        $ana = User::factory()->create(['name' => 'Ana']);
        $beto = User::factory()->create();
        $this->actingAs($ana)->putJson("/comunidad/usuarios/{$beto->id}/seguir")->assertOk();
        $this->actingAs($ana)->deleteJson("/comunidad/usuarios/{$beto->id}/seguir")->assertOk();
        $this->actingAs($ana)->putJson("/comunidad/usuarios/{$beto->id}/seguir")->assertOk();

        $respuesta = $this->actingAs($beto)->getJson('/comunidad/notificaciones')->assertOk();
        $respuesta->assertJsonPath('no_leidas', 1)->assertJsonCount(1, 'notificaciones')
            ->assertJsonPath('notificaciones.0.tipo', 'seguidor')->assertJsonPath('notificaciones.0.actor.name', 'Ana')
            ->assertJsonPath('notificaciones.0.clave', null)->assertJsonPath('notificaciones.0.leida', false);
        $this->actingAs($ana)->getJson('/comunidad/notificaciones')->assertJsonPath('no_leidas', 0)->assertJsonCount(0, 'notificaciones');
    }

    public function test_una_resena_nueva_avisa_solo_a_los_amigos_y_no_se_repite_al_editarla(): void
    {
        [$ana, $beto] = $this->amigos();
        $carla = User::factory()->create();
        $this->actingAs($carla)->putJson("/comunidad/usuarios/{$ana->id}/seguir")->assertOk();   // sigue a Ana pero no es su amiga
        DB::table('notificaciones')->truncate();

        $this->resena($ana)->assertOk();
        $this->resena($ana)->assertOk();   // editar

        $this->actingAs($beto)->getJson('/comunidad/notificaciones')
            ->assertJsonPath('no_leidas', 1)->assertJsonPath('notificaciones.0.tipo', 'resena')
            ->assertJsonPath('notificaciones.0.clave', 'tmdb-pelicula-27205')->assertJsonPath('notificaciones.0.titulo', 'Origen');
        $this->actingAs($carla)->getJson('/comunidad/notificaciones')->assertJsonPath('no_leidas', 0);
        $this->actingAs($ana)->getJson('/comunidad/notificaciones')->assertJsonPath('no_leidas', 0);
    }

    public function test_cada_persona_solo_ve_y_marca_sus_avisos(): void
    {
        [$ana, $beto] = $this->amigos();
        $avisoDeBeto = DB::table('notificaciones')->where('user_id', $beto->id)->value('id');

        auth()->logout();
        $this->patchJson("/comunidad/notificaciones/{$avisoDeBeto}/leida")->assertUnauthorized();
        $this->actingAs($ana)->patchJson("/comunidad/notificaciones/{$avisoDeBeto}/leida")->assertNotFound();
        $this->assertNull(DB::table('notificaciones')->where('id', $avisoDeBeto)->value('leida_at'));

        $this->actingAs($beto)->patchJson("/comunidad/notificaciones/{$avisoDeBeto}/leida")->assertOk();
        $this->assertNotNull(DB::table('notificaciones')->where('id', $avisoDeBeto)->value('leida_at'));
        $this->actingAs($beto)->getJson('/comunidad/notificaciones')->assertJsonPath('no_leidas', 0)->assertJsonPath('notificaciones.0.leida', true);
        $this->actingAs($beto)->patchJson('/comunidad/notificaciones/99999/leida')->assertNotFound();
    }

    public function test_marcar_todas_solo_afecta_a_quien_lo_pide(): void
    {
        [$ana, $beto] = $this->amigos();
        $this->assertSame(1, DB::table('notificaciones')->where('user_id', $ana->id)->whereNull('leida_at')->count());

        $this->actingAs($ana)->postJson('/comunidad/notificaciones/leidas')->assertOk()->assertJsonPath('no_leidas', 0);

        $this->actingAs($ana)->getJson('/comunidad/notificaciones')->assertJsonPath('no_leidas', 0);
        $this->actingAs($beto)->getJson('/comunidad/notificaciones')->assertJsonPath('no_leidas', 1);
        auth()->logout();
        $this->postJson('/comunidad/notificaciones/leidas')->assertUnauthorized();
        $this->getJson('/comunidad/notificaciones')->assertUnauthorized();
    }

    public function test_solo_se_conservan_los_ultimos_doscientos_avisos(): void
    {
        $destino = User::factory()->create();
        foreach (User::factory()->count(Avisos::MAXIMO + 3)->create() as $actor) {
            Avisos::nuevoSeguidor($actor->id, $destino->id);
        }
        $this->assertSame(Avisos::MAXIMO, DB::table('notificaciones')->where('user_id', $destino->id)->count());
        $this->actingAs($destino)->getJson('/comunidad/notificaciones')->assertJsonCount(30, 'notificaciones')->assertJsonPath('no_leidas', Avisos::MAXIMO);
    }

    public function test_al_borrar_a_una_persona_desaparecen_sus_avisos(): void
    {
        [$ana, $beto] = $this->amigos();
        $ana->delete();
        $this->assertSame(0, DB::table('notificaciones')->count());
    }
}
