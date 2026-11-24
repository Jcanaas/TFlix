<?php

namespace Tests\Feature;

use Tests\TestCase;

class InstalableTest extends TestCase
{
    public function test_el_manifiesto_es_instalable_y_sus_iconos_existen(): void
    {
        $manifiesto = json_decode(file_get_contents(public_path('manifest.webmanifest')), true, flags: JSON_THROW_ON_ERROR);

        $this->assertSame('TFlix', $manifiesto['name']);
        $this->assertSame('standalone', $manifiesto['display']);
        $this->assertSame('/', $manifiesto['start_url']);
        $tamanos = [];
        foreach ($manifiesto['icons'] as $icono) {
            $ruta = public_path(ltrim($icono['src'], '/'));
            $this->assertFileExists($ruta);
            $this->assertSame(explode('x', $icono['sizes']), array_map('strval', array_slice(getimagesize($ruta), 0, 2)));
            $tamanos[$icono['purpose']][] = $icono['sizes'];
        }
        $this->assertContains('192x192', $tamanos['any']);
        $this->assertContains('512x512', $tamanos['any']);
        $this->assertContains('512x512', $tamanos['maskable']);
    }

    public function test_la_pagina_enlaza_manifiesto_e_iconos(): void
    {
        $this->withoutVite();

        $this->get('/')->assertOk()
            ->assertSee('rel="manifest" href="/manifest.webmanifest"', false)
            ->assertSee('/iconos/apple-touch-icon.png', false);
    }
}
