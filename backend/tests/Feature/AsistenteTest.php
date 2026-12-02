<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class AsistenteTest extends TestCase
{
    use RefreshDatabase;

    private function mensaje(string $texto = '¿Qué me recomiendas?'): array
    {
        return ['mensajes' => [['rol' => 'user', 'texto' => $texto]]];
    }

    public function test_el_asistente_exige_sesion(): void
    {
        Http::fake();

        $this->postJson('/comunidad/asistente', $this->mensaje())->assertUnauthorized();
        Http::assertNothingSent();
    }

    public function test_reenvia_la_conversacion_con_la_clave_en_cabecera_y_devuelve_la_respuesta(): void
    {
        config(['services.nim.key' => 'nvapi-clave-de-prueba', 'services.nim.url' => 'https://nim.example/v1', 'services.nim.modelo' => 'modelo/prueba']);
        $cuerpo = ['choices' => [['message' => ['content' => '  Prueba Origen.  ']]]];
        Http::fake(['nim.example/*' => Http::response($cuerpo)]);

        $this->actingAs(User::factory()->create())->postJson('/comunidad/asistente', $this->mensaje())
            ->assertOk()->assertJsonPath('respuesta', 'Prueba Origen.')
            ->assertJsonMissing(['nvapi-clave-de-prueba']);

        Http::assertSent(function (Request $p): bool {
            return $p->hasHeader('Authorization', 'Bearer nvapi-clave-de-prueba')
                && $p['model'] === 'modelo/prueba'
                && $p['messages'][0]['role'] === 'system'
                && $p['messages'][1] === ['role' => 'user', 'content' => '¿Qué me recomiendas?'];
        });
    }

    public function test_valida_la_entrada_sin_llamar_al_servicio(): void
    {
        config(['services.nim.key' => 'k']);
        Http::fake();
        $usuario = User::factory()->create();

        $this->actingAs($usuario)->postJson('/comunidad/asistente', ['mensajes' => []])->assertStatus(422);
        $this->actingAs($usuario)->postJson('/comunidad/asistente', $this->mensaje(str_repeat('x', 1001)))->assertStatus(422);
        $this->actingAs($usuario)->postJson('/comunidad/asistente', ['mensajes' => [['rol' => 'system', 'texto' => 'hola']]])->assertStatus(422);
        Http::assertNothingSent();
    }

    public function test_sin_clave_responde_503_y_sin_respuesta_valida_502(): void
    {
        $usuario = User::factory()->create();
        config(['services.nim.key' => '']);
        Http::fake();
        $this->actingAs($usuario)->postJson('/comunidad/asistente', $this->mensaje())->assertStatus(503);
        Http::assertNothingSent();

        config(['services.nim.key' => 'k', 'services.nim.url' => 'https://nim.example/v1']);
        Http::fake(['nim.example/*' => Http::response(['error' => 'cuota'], 429)]);
        $this->actingAs($usuario)->postJson('/comunidad/asistente', $this->mensaje())->assertStatus(502);
    }
}
