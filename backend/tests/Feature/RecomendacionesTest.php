<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class RecomendacionesTest extends TestCase
{
    use RefreshDatabase;

    private const DATOS = ['clave' => 'tmdb-pelicula-27205', 'titulo' => 'Origen'];

    private function seguir(User $quien, User $a): void
    {
        $this->actingAs($quien)->putJson("/comunidad/usuarios/{$a->id}/seguir")->assertOk();
    }

    private function amigos(): array
    {
        $ana = User::factory()->create(['name' => 'Ana']);
        $beto = User::factory()->create(['name' => 'Beto']);
        $this->seguir($ana, $beto);
        $this->seguir($beto, $ana);
        DB::table('notificaciones')->truncate();

        return [$ana, $beto];
    }

    public function test_un_amigo_mutuo_recibe_la_recomendacion_como_aviso(): void
    {
        [$ana, $beto] = $this->amigos();

        $this->actingAs($ana)->postJson('/comunidad/recomendaciones', [...self::DATOS, 'amigo_id' => $beto->id])->assertCreated()->assertJson(['enviada' => true]);

        $this->actingAs($beto)->getJson('/comunidad/notificaciones')->assertJsonPath('no_leidas', 1)
            ->assertJsonPath('notificaciones.0.tipo', 'recomendacion')->assertJsonPath('notificaciones.0.clave', 'tmdb-pelicula-27205')
            ->assertJsonPath('notificaciones.0.titulo', 'Origen')->assertJsonPath('notificaciones.0.actor.name', 'Ana');
        $this->actingAs($ana)->getJson('/comunidad/notificaciones')->assertJsonPath('no_leidas', 0);
    }

    public function test_solo_se_recomienda_a_amigos_mutuos(): void
    {
        [$ana] = $this->amigos();
        $soloLoSigoYo = User::factory()->create();
        $soloMeSigue = User::factory()->create();
        $desconocido = User::factory()->create();
        $this->seguir($ana, $soloLoSigoYo);
        $this->seguir($soloMeSigue, $ana);

        foreach ([$soloLoSigoYo, $soloMeSigue, $desconocido] as $otro) {
            $this->actingAs($ana)->postJson('/comunidad/recomendaciones', [...self::DATOS, 'amigo_id' => $otro->id])->assertForbidden();
            $this->assertSame(0, DB::table('notificaciones')->where('user_id', $otro->id)->where('tipo', 'recomendacion')->count());
        }
        $this->actingAs($ana)->postJson('/comunidad/recomendaciones', [...self::DATOS, 'amigo_id' => $ana->id])->assertUnprocessable();
    }

    public function test_deja_de_ser_posible_si_se_deja_de_seguir(): void
    {
        [$ana, $beto] = $this->amigos();
        $this->actingAs($beto)->deleteJson("/comunidad/usuarios/{$ana->id}/seguir")->assertOk();

        $this->actingAs($ana)->postJson('/comunidad/recomendaciones', [...self::DATOS, 'amigo_id' => $beto->id])->assertForbidden();
    }

    public function test_valida_los_datos_y_pide_sesion(): void
    {
        [$ana, $beto] = $this->amigos();
        $this->actingAs($ana);
        foreach ([['clave' => 'rara'], ['clave' => 'tmdb-pelicula-1/../x'], ['titulo' => ''], ['titulo' => str_repeat('a', 256)], ['amigo_id' => 99999], ['amigo_id' => 'x']] as $malo) {
            $this->postJson('/comunidad/recomendaciones', [...self::DATOS, 'amigo_id' => $beto->id, ...$malo])->assertUnprocessable();
        }
        $this->postJson('/comunidad/recomendaciones', [])->assertUnprocessable();
        auth()->logout();
        $this->postJson('/comunidad/recomendaciones', [...self::DATOS, 'amigo_id' => $beto->id])->assertUnauthorized();
        $this->getJson('/comunidad/amigos')->assertUnauthorized();
    }

    public function test_recomendar_otra_vez_el_mismo_titulo_vuelve_a_avisar_sin_duplicar(): void
    {
        [$ana, $beto] = $this->amigos();
        $datos = [...self::DATOS, 'amigo_id' => $beto->id];
        $this->actingAs($ana)->postJson('/comunidad/recomendaciones', $datos)->assertCreated();
        $aviso = DB::table('notificaciones')->where('user_id', $beto->id)->value('id');
        $this->actingAs($beto)->patchJson("/comunidad/notificaciones/{$aviso}/leida")->assertOk();

        $this->actingAs($ana)->postJson('/comunidad/recomendaciones', $datos)->assertCreated();

        $this->assertSame(1, DB::table('notificaciones')->where('user_id', $beto->id)->count());
        $this->actingAs($beto)->getJson('/comunidad/notificaciones')->assertJsonPath('no_leidas', 1);
    }

    public function test_la_lista_de_amigos_solo_incluye_seguimientos_mutuos(): void
    {
        [$ana, $beto] = $this->amigos();
        $this->seguir($ana, User::factory()->create(['name' => 'Solo yo lo sigo']));
        $this->seguir(User::factory()->create(['name' => 'Solo me sigue']), $ana);

        $this->actingAs($ana)->getJson('/comunidad/amigos')->assertOk()->assertJsonCount(1, 'amigos')->assertJsonPath('amigos.0.name', 'Beto')
            ->assertJsonMissingPath('amigos.0.email');
        $this->actingAs($beto)->getJson('/comunidad/amigos')->assertJsonPath('amigos.0.name', 'Ana');
    }
}
