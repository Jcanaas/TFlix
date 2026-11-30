<?php

namespace Tests\Feature;

use Tests\TestCase;

class PaginaNoEncontradaTest extends TestCase
{
    public function test_una_ruta_inexistente_muestra_la_pagina_amable_con_enlace_al_inicio(): void
    {
        $respuesta = $this->get('/esto-no-existe');

        $respuesta->assertNotFound();
        $respuesta->assertSee('No encontramos esta página');
        $respuesta->assertSee('Volver al inicio');
    }

    public function test_una_peticion_json_sigue_recibiendo_json(): void
    {
        $this->getJson('/esto-no-existe')->assertNotFound()->assertJsonStructure(['message']);
    }
}
