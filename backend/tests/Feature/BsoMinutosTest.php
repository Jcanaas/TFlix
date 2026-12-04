<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class BsoMinutosTest extends TestCase
{
    use RefreshDatabase;

    private function datos(array $extra = []): array
    {
        return $extra + ['obra' => 'tmdb-pelicula-438631', 'album' => 1732115750, 'pista' => 'Eclipse', 'segundos' => 3125];
    }

    public function test_leer_es_publico_y_escribir_exige_sesion(): void
    {
        $this->getJson('/comunidad/bso/minutos?obra=tmdb-pelicula-1&album=5')->assertOk()->assertJsonPath('minutos', []);
        $this->postJson('/comunidad/bso/minutos', $this->datos())->assertUnauthorized();
        $this->putJson('/comunidad/bso/minutos/1/voto', ['valor' => 1])->assertUnauthorized();
        $this->deleteJson('/comunidad/bso/minutos/1')->assertUnauthorized();
    }

    public function test_proponer_valida_la_entrada(): void
    {
        $ana = User::factory()->create();

        foreach ([['obra' => 'otra-cosa'], ['album' => 0], ['pista' => ''], ['segundos' => -1], ['segundos' => 21601], ['segundos' => 'abc']] as $mala) {
            $this->actingAs($ana)->postJson('/comunidad/bso/minutos', $this->datos($mala))->assertStatus(422);
        }
        $this->getJson('/comunidad/bso/minutos?obra=mal&album=1')->assertStatus(422);
        $this->assertSame(0, DB::table('bso_minutos')->count());
    }

    public function test_una_propuesta_por_persona_y_pista_se_corrige_y_reinicia_los_votos(): void
    {
        $ana = User::factory()->create();
        $bea = User::factory()->create();

        $id = $this->actingAs($ana)->postJson('/comunidad/bso/minutos', $this->datos())->assertCreated()->json('id');
        $this->actingAs($bea)->putJson("/comunidad/bso/minutos/$id/voto", ['valor' => 1])->assertOk();
        $this->actingAs($ana)->postJson('/comunidad/bso/minutos', $this->datos(['segundos' => 3200]))->assertOk()->assertJsonPath('id', $id);

        $this->assertSame(1, DB::table('bso_minutos')->count());
        $this->assertSame(3200, DB::table('bso_minutos')->value('segundos'));
        $this->assertSame(0, DB::table('bso_minuto_votos')->count(), 'al corregir el minuto, los votos anteriores ya no valen');
    }

    public function test_votar_suma_cambia_y_quita_pero_no_se_puede_votar_la_propia(): void
    {
        $ana = User::factory()->create();
        $bea = User::factory()->create(['name' => 'Bea']);
        $id = $this->actingAs($ana)->postJson('/comunidad/bso/minutos', $this->datos())->json('id');

        $this->actingAs($ana)->putJson("/comunidad/bso/minutos/$id/voto", ['valor' => 1])->assertForbidden();
        $this->actingAs($bea)->putJson("/comunidad/bso/minutos/$id/voto", ['valor' => 2])->assertStatus(422);
        $this->actingAs($bea)->putJson("/comunidad/bso/minutos/$id/voto", ['valor' => 1])->assertOk();

        $propuesta = $this->actingAs($bea)->getJson('/comunidad/bso/minutos?obra=tmdb-pelicula-438631&album=1732115750')->json('minutos.Eclipse.0');
        $this->assertSame(2, $propuesta['puntos'], 'la propuesta cuenta +1 y el voto suma otro');
        $this->assertSame(1, $propuesta['mi_voto']);
        $this->assertFalse($propuesta['es_mio']);

        $this->actingAs($bea)->putJson("/comunidad/bso/minutos/$id/voto", ['valor' => -1])->assertOk();
        $this->assertSame(0, $this->getJson('/comunidad/bso/minutos?obra=tmdb-pelicula-438631&album=1732115750')->json('minutos.Eclipse.0.puntos'));

        $this->actingAs($bea)->deleteJson("/comunidad/bso/minutos/$id/voto")->assertOk();
        $this->assertSame(1, $this->getJson('/comunidad/bso/minutos?obra=tmdb-pelicula-438631&album=1732115750')->json('minutos.Eclipse.0.puntos'));
        $this->actingAs($bea)->putJson('/comunidad/bso/minutos/9999/voto', ['valor' => 1])->assertNotFound();
    }

    public function test_el_indice_ordena_por_puntos_y_marca_lo_mio(): void
    {
        $ana = User::factory()->create();
        $bea = User::factory()->create();
        $carla = User::factory()->create();
        $a = $this->actingAs($ana)->postJson('/comunidad/bso/minutos', $this->datos(['segundos' => 100]))->json('id');
        $b = $this->actingAs($bea)->postJson('/comunidad/bso/minutos', $this->datos(['segundos' => 200]))->json('id');
        $this->actingAs($carla)->putJson("/comunidad/bso/minutos/$b/voto", ['valor' => 1])->assertOk();
        $this->actingAs($ana)->putJson("/comunidad/bso/minutos/$b/voto", ['valor' => 1])->assertOk();

        $lista = $this->actingAs($ana)->getJson('/comunidad/bso/minutos?obra=tmdb-pelicula-438631&album=1732115750')->json('minutos.Eclipse');

        $this->assertSame([200, 100], array_column($lista, 'segundos'), 'la más votada va primero');
        $this->assertSame([false, true], array_column($lista, 'es_mio'));
        $this->assertSame([1, 0], array_column($lista, 'mi_voto'));
        $this->assertArrayNotHasKey('email', $lista[0]);
    }

    public function test_borrar_solo_su_autor_o_un_administrador(): void
    {
        $ana = User::factory()->create();
        $bea = User::factory()->create();
        $admin = User::factory()->create(['rol' => 'admin']);
        $id = $this->actingAs($ana)->postJson('/comunidad/bso/minutos', $this->datos())->json('id');

        $this->actingAs($bea)->deleteJson("/comunidad/bso/minutos/$id")->assertForbidden();
        $this->actingAs($admin)->deleteJson("/comunidad/bso/minutos/$id")->assertOk();
        $this->assertSame(0, DB::table('bso_minutos')->count());

        $otro = $this->actingAs($ana)->postJson('/comunidad/bso/minutos', $this->datos())->json('id');
        $this->actingAs($ana)->deleteJson("/comunidad/bso/minutos/$otro")->assertOk();
        $this->actingAs($ana)->deleteJson("/comunidad/bso/minutos/$otro")->assertNotFound();
    }

    public function test_borrar_la_cuenta_borra_sus_propuestas_y_votos(): void
    {
        $ana = User::factory()->create();
        $bea = User::factory()->create();
        $id = $this->actingAs($ana)->postJson('/comunidad/bso/minutos', $this->datos())->json('id');
        $this->actingAs($bea)->putJson("/comunidad/bso/minutos/$id/voto", ['valor' => 1])->assertOk();

        $ana->delete();

        $this->assertSame(0, DB::table('bso_minutos')->count());
        $this->assertSame(0, DB::table('bso_minuto_votos')->count());
    }
}
