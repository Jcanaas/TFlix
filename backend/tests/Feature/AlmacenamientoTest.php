<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class AlmacenamientoTest extends TestCase
{
    use RefreshDatabase;

    private const RESUMEN = [
        'activas' => ['carpetas' => 1, 'bytes' => 4096],
        'inactivas' => ['carpetas' => 2, 'bytes' => 20480],
        'eliminables' => ['carpetas' => 1, 'bytes' => 8192],
        'minimo_segundos' => 600,
    ];

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.superadmin_email' => ' Admin@Example.com ', 'services.streaming.secret' => str_repeat('a', 64)]);
    }

    private function admin(): User
    {
        return User::factory()->create(['email' => 'admin@example.com']);
    }

    public function test_solo_un_administrador_ve_y_limpia_el_almacenamiento(): void
    {
        Http::fake();
        $this->getJson('/comunidad/ajustes/almacenamiento')->assertUnauthorized();
        $this->postJson('/comunidad/ajustes/almacenamiento/limpiar')->assertUnauthorized();

        $this->actingAs(User::factory()->create(['email' => 'visitante@example.com']));
        $this->getJson('/comunidad/ajustes/almacenamiento')->assertForbidden();
        $this->postJson('/comunidad/ajustes/almacenamiento/limpiar')->assertForbidden();
        Http::assertNothingSent();
    }

    public function test_un_administrador_con_rol_tambien_tiene_acceso_y_sin_superadmin_solo_ellos(): void
    {
        config(['services.superadmin_email' => '']);
        Http::fake(['127.0.0.1:43127/*' => Http::response(self::RESUMEN)]);
        $this->actingAs(User::factory()->create(['email' => 'admin@example.com']))->getJson('/comunidad/ajustes/almacenamiento')->assertForbidden();
        $this->actingAs(User::factory()->create(['rol' => 'admin']))->getJson('/comunidad/ajustes/almacenamiento')->assertOk();
    }

    public function test_muestra_el_resumen_validado_del_motor(): void
    {
        Http::fake(['127.0.0.1:43127/*' => Http::sequence()->push([...self::RESUMEN, 'ruta' => '/tmp/secreta'])->push(['activas' => 'no'])->push(self::RESUMEN, 500)]);
        $this->actingAs($this->admin());
        $this->getJson('/comunidad/ajustes/almacenamiento')->assertOk()->assertExactJson(self::RESUMEN);
        Http::assertSent(fn (Request $r) => $r->method() === 'GET' && str_ends_with($r->url(), '/almacenamiento') && $r->hasHeader('Authorization'));
        $this->getJson('/comunidad/ajustes/almacenamiento')->assertStatus(502);
        $this->getJson('/comunidad/ajustes/almacenamiento')->assertStatus(502);
    }

    public function test_limpia_y_devuelve_lo_borrado(): void
    {
        Http::fake(['127.0.0.1:43127/*' => Http::sequence()->push(['borradas' => 1, 'bytes' => 8192, 'ruta' => '/tmp/x'])->push(['borradas' => -1, 'bytes' => 0])]);
        $this->actingAs($this->admin());
        $this->postJson('/comunidad/ajustes/almacenamiento/limpiar')->assertOk()->assertExactJson(['borradas' => 1, 'bytes' => 8192]);
        Http::assertSent(fn (Request $r) => $r->method() === 'POST' && str_ends_with($r->url(), '/almacenamiento/limpiar'));
        $this->postJson('/comunidad/ajustes/almacenamiento/limpiar')->assertStatus(502);
    }

    public function test_si_el_motor_no_responde_informa_sin_detalles(): void
    {
        Http::fake(['127.0.0.1:43127/*' => Http::failedConnection()]);
        $this->actingAs($this->admin());
        $this->getJson('/comunidad/ajustes/almacenamiento')->assertStatus(503)->assertJsonMissingPath('exception');
        $this->postJson('/comunidad/ajustes/almacenamiento/limpiar')->assertStatus(503);
    }

    public function test_la_cuenta_indica_si_puede_administrar(): void
    {
        $this->actingAs($this->admin())->getJson('/comunidad/usuario')->assertJsonPath('usuario.puede_administrar', true);
        $this->actingAs(User::factory()->create(['email' => 'visitante@example.com']))->getJson('/comunidad/usuario')->assertJsonPath('usuario.puede_administrar', false);
        $this->app['auth']->guard()->logout();
        $this->getJson('/comunidad/usuario')->assertJsonPath('usuario', null);
    }
}
