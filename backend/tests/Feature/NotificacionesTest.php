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

    public function test_las_nuevas_traen_solo_lo_posterior_sin_leer_y_propio_de_viejo_a_nuevo(): void
    {
        $beto = User::factory()->create();
        $actores = User::factory()->count(3)->create();
        foreach ($actores as $actor) {
            $this->actingAs($actor)->putJson("/comunidad/usuarios/{$beto->id}/seguir")->assertOk();
        }
        $ids = DB::table('notificaciones')->where('user_id', $beto->id)->orderBy('id')->pluck('id')->all();
        $otro = User::factory()->create();
        $this->actingAs($actores[0])->putJson("/comunidad/usuarios/{$otro->id}/seguir")->assertOk();   // un aviso ajeno no debe colarse

        $r = $this->actingAs($beto)->getJson('/comunidad/notificaciones/nuevas?despues=0')->assertOk();
        $this->assertSame($ids, array_column($r->json('notificaciones'), 'id'));
        $r->assertJsonPath('no_leidas', 3)->assertJsonPath('notificaciones.0.tipo', 'seguidor')->assertJsonPath('notificaciones.0.actor.name', $actores[0]->name);

        $this->actingAs($beto)->getJson("/comunidad/notificaciones/nuevas?despues={$ids[0]}")->assertJsonCount(2, 'notificaciones')->assertJsonPath('notificaciones.0.id', $ids[1]);
        $this->actingAs($beto)->getJson("/comunidad/notificaciones/nuevas?despues={$ids[2]}")->assertJsonCount(0, 'notificaciones');

        $this->actingAs($beto)->patchJson("/comunidad/notificaciones/{$ids[1]}/leida")->assertOk();   // las ya leídas no vuelven a salir como toast
        $this->actingAs($beto)->getJson("/comunidad/notificaciones/nuevas?despues={$ids[0]}")->assertJsonCount(1, 'notificaciones')->assertJsonPath('notificaciones.0.id', $ids[2])->assertJsonPath('no_leidas', 2);
    }

    public function test_las_nuevas_se_limitan_a_diez_y_validan_el_parametro(): void
    {
        $beto = User::factory()->create();
        foreach (User::factory()->count(12)->create() as $actor) {
            Avisos::nuevoSeguidor($actor->id, $beto->id);
        }
        $this->actingAs($beto)->getJson('/comunidad/notificaciones/nuevas?despues=0')->assertOk()->assertJsonCount(10, 'notificaciones');
        foreach (['', '?despues=abc', '?despues=-1', '?despues=1.5'] as $consulta) {
            $this->actingAs($beto)->getJson('/comunidad/notificaciones/nuevas'.$consulta)->assertUnprocessable();
        }
        auth()->logout();
        $this->getJson('/comunidad/notificaciones/nuevas?despues=0')->assertUnauthorized();
    }

    public function test_cada_tipo_de_aviso_llega_por_las_nuevas(): void
    {
        [$ana, $beto] = $this->amigos();
        DB::table('notificaciones')->truncate();
        $lista = $this->actingAs($ana)->postJson('/comunidad/listas', ['nombre' => 'Para ver en pareja'])->json('lista.id');
        $this->actingAs($ana)->postJson("/comunidad/listas/{$lista}/colaboradores", ['usuario_id' => $beto->id])->assertCreated();
        $this->actingAs($ana)->postJson('/comunidad/recomendaciones', ['clave' => 'tmdb-pelicula-27205', 'titulo' => 'Origen', 'amigo_id' => $beto->id])->assertCreated();
        $sala = $this->actingAs($ana)->postJson('/comunidad/salas', ['clave' => 'tmdb-pelicula-27205', 'titulo' => 'Origen'])->json('codigo');
        $this->actingAs($ana)->postJson("/comunidad/salas/{$sala}/invitar", ['amigo_id' => $beto->id])->assertCreated();
        $this->resena($ana)->assertOk();

        $tipos = array_column($this->actingAs($beto)->getJson('/comunidad/notificaciones/nuevas?despues=0')->json('notificaciones'), 'tipo');
        $this->assertSame(['invitacion', 'recomendacion', 'sala', 'resena'], $tipos);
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
