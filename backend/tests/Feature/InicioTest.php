<?php

namespace Tests\Feature;

use Tests\TestCase;

class InicioTest extends TestCase
{
    public function test_la_pantalla_inicial_presenta_la_busqueda_de_fuentes_y_reproduccion(): void
    {
        $this->withoutVite();

        $this->get('/')
            ->assertOk()
            ->assertHeader('Vary', 'Accept')
            ->assertSee('lang="es"', false)
            ->assertSee('Tu próxima historia empieza aquí.')
            ->assertDontSee('id="aplicacion-comunidad"', false)
            ->assertSee('reproducción en streaming.')
            ->assertSee('id="aplicacion-catalogo"', false)
            ->assertSee('This product uses the TMDB API but is not endorsed or certified by TMDB.');
    }

    public function test_las_pantallas_de_detalle_sirven_la_aplicacion(): void
    {
        $this->withoutVite();

        foreach (['/pelicula/550', '/serie/1399', '/anime/serie/7442'] as $ruta) {
            $this->get($ruta)->assertOk()->assertSee('id="aplicacion-catalogo"', false);
        }
        $this->get('/pelicula/no%20valido')->assertNotFound();
    }
}
