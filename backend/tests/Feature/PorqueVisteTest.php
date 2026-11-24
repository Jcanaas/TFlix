<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class PorqueVisteTest extends TestCase
{
    use RefreshDatabase;

    private const RUTA = '/comunidad/porque-viste';

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.tmdb.key' => 'prueba', 'cache.default' => 'array']);
        Http::preventStrayRequests();
    }

    private function visto(User $usuario, string $clave, string $marca = ''): void
    {
        DB::table('vistos')->insert(['user_id' => $usuario->id, 'clave' => $clave, 'marca' => $marca, 'created_at' => now()]);
    }

    private function puntuar(User $usuario, string $clave, int $nota, ?string $titulo = null): void
    {
        DB::table('resenas')->insert(['user_id' => $usuario->id, 'pelicula_id' => $clave, 'titulo' => 'Título de reseña',
            'texto' => 'Texto de reseña', 'pelicula_titulo' => $titulo, 'puntuacion' => $nota]);
    }

    private function resultados(int ...$ids): array
    {
        return ['results' => array_map(fn ($id) => ['id' => $id, 'title' => "Película $id"], $ids)];
    }

    public function test_exige_sesion_y_no_consulta_tmdb_sin_origenes_elegibles(): void
    {
        [$ana, $beto] = User::factory()->count(2)->create();
        $this->getJson(self::RUTA)->assertUnauthorized();
        $this->visto($ana, 'tmdb-pelicula-1');
        $this->puntuar($beto, 'tmdb-pelicula-1', 5);
        $this->puntuar($ana, 'tmdb-pelicula-2', 5);
        $this->visto($ana, 'tmdb-pelicula-3');
        $this->puntuar($ana, 'tmdb-pelicula-3', 3);
        foreach (['anime-pelicula-4', 'tmdb-serie-4', 'tmdb-pelicula-invalida'] as $clave) {
            $this->visto($ana, $clave);
            $this->puntuar($ana, $clave, 4);
        }
        $this->actingAs($ana)->getJson(self::RUTA.'?user_id='.$beto->id)->assertOk()->assertExactJson(['filas' => []]);
        Http::assertNothingSent();
    }

    public function test_toma_las_tres_ultimas_vistas_y_elimina_vistos_duplicados_y_filas_vacias(): void
    {
        $ana = User::factory()->create();
        foreach ([1, 2, 3, 4] as $id) {
            $this->visto($ana, "tmdb-pelicula-$id");
            $this->puntuar($ana, "tmdb-pelicula-$id", $id === 4 ? 4 : 5, "Origen $id");
        }
        $this->visto($ana, 'tmdb-pelicula-5'); // Excluir aunque no la haya reseñado.
        $this->visto($ana, 'tmdb-serie-10', 'T1E1'); // No es la película 10.
        Http::fake([
            '*/movie/4/recommendations?*' => Http::response($this->resultados(4, 1, 5, 10, 10, 11)),
            '*/movie/3/recommendations?*' => Http::response($this->resultados(11, 12)),
            '*/movie/2/recommendations?*' => Http::response($this->resultados(5, 12)),
        ]);
        $respuesta = $this->actingAs($ana)->getJson(self::RUTA)->assertOk()->assertJsonCount(2, 'filas')
            ->assertJsonPath('filas.0.origen', 4)->assertJsonPath('filas.0.titulo', 'Origen 4')
            ->assertJsonPath('filas.1.origen', 3);
        $this->assertSame([10, 11], array_column($respuesta->json('filas.0.resultados'), 'id'));
        $this->assertSame([12], array_column($respuesta->json('filas.1.resultados'), 'id'));
        Http::assertSentCount(3);
    }

    public function test_cachea_solo_lo_publico_seis_horas_y_recalcula_por_cuenta(): void
    {
        [$ana, $beto] = User::factory()->count(2)->create();
        foreach ([[$ana, 'Origen de Ana'], [$beto, 'Origen de Beto']] as [$usuario, $titulo]) {
            $this->visto($usuario, 'tmdb-pelicula-1');
            $this->puntuar($usuario, 'tmdb-pelicula-1', 5, $titulo);
        }
        $this->visto($beto, 'tmdb-pelicula-7');
        Http::fake(['*/movie/1/recommendations?*' => Http::sequence()->push($this->resultados(7, 8))->push($this->resultados(9))]);
        $respuesta = $this->actingAs($ana)->getJson(self::RUTA)->assertOk()->assertJsonCount(2, 'filas.0.resultados');
        $this->assertTrue($respuesta->headers->hasCacheControlDirective('private'));
        $this->assertTrue($respuesta->headers->hasCacheControlDirective('no-store'));
        $this->travel(359)->minutes();
        $this->actingAs($beto)->getJson(self::RUTA.'?user_id='.$ana->id)->assertJsonPath('filas.0.titulo', 'Origen de Beto')
            ->assertJsonCount(1, 'filas.0.resultados')->assertJsonPath('filas.0.resultados.0.id', 8);
        $this->visto($beto, 'tmdb-pelicula-8');
        $this->getJson(self::RUTA)->assertExactJson(['filas' => []]);
        Http::assertSentCount(1);
        $this->travel(2)->minutes();
        $this->getJson(self::RUTA)->assertJsonPath('filas.0.resultados.0.id', 9);
        Http::assertSentCount(2);
    }

    public function test_un_fallo_parcial_no_se_cachea_y_una_respuesta_vacia_valida_si(): void
    {
        $ana = User::factory()->create();
        foreach ([1, 2, 3] as $id) {
            $this->visto($ana, "tmdb-pelicula-$id");
            $this->puntuar($ana, "tmdb-pelicula-$id", 4);
        }
        Http::fake([
            '*/movie/1/recommendations?*' => Http::sequence()->push([], 502)->push($this->resultados(11)),
            '*/movie/2/recommendations?*' => Http::response($this->resultados(12)),
            '*/movie/3/recommendations?*' => Http::sequence()->push('{}')->push($this->resultados()),
        ]);
        $this->actingAs($ana)->getJson(self::RUTA)->assertOk()->assertJsonCount(1, 'filas')->assertJsonPath('filas.0.origen', 2);
        $this->getJson(self::RUTA)->assertOk()->assertJsonCount(2, 'filas')->assertJsonPath('filas.1.origen', 1);
        $this->getJson(self::RUTA)->assertOk()->assertJsonCount(2, 'filas');
        Http::assertSentCount(5);
    }
}
