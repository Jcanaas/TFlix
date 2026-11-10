<?php

namespace Tests\Feature;

use Tests\TestCase;

class InicioTest extends TestCase
{
    public function test_la_pantalla_inicial_presenta_la_aplicacion_sin_prometer_funciones_disponibles(): void
    {
        $this->withoutVite();

        $this->get('/')
            ->assertOk()
            ->assertHeader('Vary', 'Accept')
            ->assertSee('lang="es"', false)
            ->assertSee('Buenas historias.')
            ->assertSee('id="como-funciona"', false)
            ->assertSee('La reproducción estará disponible más adelante.')
            ->assertSee('id="aplicacion-catalogo"', false)
            ->assertSee('This product uses the TMDB API but is not endorsed or certified by TMDB.');
    }
}
