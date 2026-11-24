<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class RecomendacionesPersonasTest extends TestCase
{
    private const PERSONAS = ['1019' => 'Mads Mikkelsen', '1480886' => 'Hideo Kojima', '138' => 'Quentin Tarantino', '57865' => 'Álex de la Iglesia',
        '2452721' => 'Jordi Wild', '190' => 'Clint Eastwood', '11288' => 'Robert Pattinson', '287' => 'Brad Pitt'];

    /** @return array<string, array<string, mixed>> */
    private function datos(): array
    {
        return json_decode((string) file_get_contents(resource_path('recomendaciones-personas.json')), true, flags: JSON_THROW_ON_ERROR);
    }

    private function fichaFalsa(int $id, string $nombre): void
    {
        Http::fake(['api.themoviedb.org/*' => Http::response(['id' => $id, 'name' => $nombre, 'known_for_department' => 'Acting', 'combined_credits' => ['cast' => [], 'crew' => []]])]);
    }

    public function test_el_archivo_trae_diez_peliculas_validas_por_cada_persona_pedida(): void
    {
        $datos = $this->datos();
        $this->assertSame(array_keys(self::PERSONAS), array_keys($datos));
        foreach ($datos as $personaId => $lista) {
            $this->assertSame(self::PERSONAS[$personaId], $lista['nombre']);
            $this->assertSame('el equipo de TFlix', $lista['aportada_por']);
            $this->assertNull($lista['fuente_url'], 'sin fuente verificada no se inventa ninguna');
            $this->assertCount(10, $lista['peliculas'], $lista['nombre']);
            $ids = array_column($lista['peliculas'], 'id');
            $this->assertSame($ids, array_values(array_unique($ids)), "{$lista['nombre']}: sin repetidas");
            foreach ($lista['peliculas'] as $pelicula) {
                $this->assertIsInt($pelicula['id']);
                $this->assertNotSame('', trim($pelicula['titulo']));
                $this->assertMatchesRegularExpression('/\A(\/[A-Za-z0-9_-]+\.(jpg|jpeg|png|webp))?\z/', (string) $pelicula['poster']);
                $this->assertMatchesRegularExpression('/\A\d{4}-\d{2}-\d{2}\z/', $pelicula['fecha_estreno']);
            }
        }
    }

    public function test_la_ficha_de_una_persona_con_lista_incluye_sus_recomendaciones_atribuidas_al_equipo(): void
    {
        $this->fichaFalsa(1019, 'Mads Mikkelsen');

        $respuesta = $this->getJson('/catalogo/persona/1019')->assertOk()
            ->assertJsonPath('recomendaciones.aportada_por', 'el equipo de TFlix')->assertJsonPath('recomendaciones.fuente_url', null)
            ->assertJsonCount(10, 'recomendaciones.peliculas')->assertJsonPath('recomendaciones.peliculas.0.titulo', 'Taxi Driver')
            ->assertJsonPath('recomendaciones.peliculas.0.id', 103)->assertJsonPath('recomendaciones.peliculas.0.tipo', 'pelicula')
            ->assertJsonPath('recomendaciones.peliculas.0.catalogo', 'tmdb')->assertJsonPath('recomendaciones.peliculas.6.titulo', 'Mi vida es mi vida');
        $this->assertSame('1976-02-09', $respuesta->json('recomendaciones.peliculas.0.fecha_estreno'));
    }

    public function test_una_persona_sin_lista_no_recibe_recomendaciones(): void
    {
        $this->fichaFalsa(525, 'Christopher Nolan');

        $this->getJson('/catalogo/persona/525')->assertOk()->assertJsonPath('recomendaciones', null);
    }

    public function test_las_ocho_personas_tienen_su_ficha_con_diez_recomendaciones(): void
    {
        Http::fake(['api.themoviedb.org/*' => fn ($peticion) => Http::response([
            'id' => (int) basename(parse_url($peticion->url(), PHP_URL_PATH)), 'name' => 'Persona', 'known_for_department' => 'Acting', 'combined_credits' => ['cast' => [], 'crew' => []],
        ])]);
        foreach (array_keys(self::PERSONAS) as $id) {
            $this->getJson("/catalogo/persona/{$id}")->assertOk()->assertJsonCount(10, 'recomendaciones.peliculas');
        }
    }
}
