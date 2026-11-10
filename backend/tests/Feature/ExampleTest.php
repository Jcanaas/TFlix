<?php

namespace Tests\Feature;

use Tests\TestCase;

class ExampleTest extends TestCase
{
    public function test_la_aplicacion_responde_correctamente(): void
    {
        $this->getJson('/')
            ->assertOk()
            ->assertExactJson(['aplicacion' => 'TFlix']);
    }
}
