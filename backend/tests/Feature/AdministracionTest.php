<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class AdministracionTest extends TestCase
{
    use RefreshDatabase;

    private const CLAVE = 'tmdb-pelicula-27205';

    private User $superadmin;

    private User $admin;

    private User $usuario;

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.superadmin_email' => 'lord@example.com']);
        $this->superadmin = User::factory()->create(['name' => 'Lord de las Cañas', 'email' => 'Lord@Example.com']);
        $this->admin = User::factory()->create(['name' => 'Admin', 'rol' => 'admin']);
        $this->usuario = User::factory()->create(['name' => 'Normal']);
    }

    private function resenaDe(User $autor): int
    {
        $this->actingAs($autor)->putJson('/comunidad/peliculas/'.self::CLAVE.'/resena', ['titulo' => 'Genial', 'puntuacion' => 5, 'texto' => 'El final es...'])->assertOk();

        return DB::table('resenas')->where('user_id', $autor->id)->value('id');
    }

    public function test_la_cuenta_dice_su_rol(): void
    {
        $this->actingAs($this->superadmin)->getJson('/comunidad/usuario')->assertJsonPath('usuario.rol', 'superadmin')->assertJsonPath('usuario.puede_administrar', true);
        $this->actingAs($this->admin)->getJson('/comunidad/usuario')->assertJsonPath('usuario.rol', 'admin')->assertJsonPath('usuario.puede_administrar', true);
        $this->actingAs($this->usuario)->getJson('/comunidad/usuario')->assertJsonPath('usuario.rol', 'usuario')->assertJsonPath('usuario.puede_administrar', false);
        $this->actingAs($this->usuario)->getJson("/comunidad/usuarios/{$this->admin->id}")->assertJsonPath('perfil.rol', 'admin');
        $this->assertTrue($this->superadmin->esAdmin() && $this->superadmin->esSuperadmin());
        config(['services.superadmin_email' => '']);
        $this->assertFalse($this->superadmin->fresh()->esAdmin(), 'sin correo configurado nadie es superadmin');
    }

    public function test_solo_los_administradores_marcan_y_quitan_spoilers(): void
    {
        $id = $this->resenaDe($this->usuario);
        $this->actingAs($this->usuario)->putJson("/comunidad/resenas/{$id}/spoiler")->assertForbidden();
        $this->actingAs($this->usuario)->getJson('/comunidad/peliculas/'.self::CLAVE.'/resenas')->assertJsonPath('resenas.0.spoiler', false);

        $this->actingAs($this->admin)->putJson("/comunidad/resenas/{$id}/spoiler")->assertOk()->assertJsonPath('spoiler', true);
        $this->actingAs($this->usuario)->getJson('/comunidad/peliculas/'.self::CLAVE.'/resenas')->assertJsonPath('resenas.0.spoiler', true);
        $this->actingAs($this->usuario)->getJson("/comunidad/usuarios/{$this->usuario->id}")->assertJsonPath('perfil.resenas.0.spoiler', true);
        $this->actingAs($this->usuario)->deleteJson("/comunidad/resenas/{$id}/spoiler")->assertForbidden();
        $this->actingAs($this->superadmin)->deleteJson("/comunidad/resenas/{$id}/spoiler")->assertOk()->assertJsonPath('spoiler', false);
        $this->actingAs($this->admin)->putJson('/comunidad/resenas/99999/spoiler')->assertNotFound();
        auth()->logout();
        $this->putJson("/comunidad/resenas/{$id}/spoiler")->assertUnauthorized();
    }

    public function test_el_spoiler_llega_a_la_actividad_de_los_amigos(): void
    {
        $id = $this->resenaDe($this->usuario);
        $this->actingAs($this->usuario)->putJson("/comunidad/usuarios/{$this->admin->id}/seguir")->assertOk();
        $this->actingAs($this->admin)->putJson("/comunidad/usuarios/{$this->usuario->id}/seguir")->assertOk();
        $this->actingAs($this->admin)->putJson("/comunidad/resenas/{$id}/spoiler")->assertOk();

        $this->actingAs($this->admin)->getJson('/comunidad/actividad')->assertJsonPath('actividad.0.tipo', 'resena')->assertJsonPath('actividad.0.spoiler', true);
    }

    public function test_los_administradores_borran_resenas_ajenas_con_sus_comentarios(): void
    {
        $id = $this->resenaDe($this->usuario);
        $this->actingAs($this->admin)->postJson("/comunidad/resenas/{$id}/comentarios", ['texto' => 'Hola'])->assertCreated();
        $this->actingAs($this->admin)->putJson("/comunidad/resenas/{$id}/me-gusta")->assertOk();

        $this->actingAs($this->usuario)->deleteJson("/comunidad/resenas/{$id}")->assertForbidden();   // por esta vía solo moderan los administradores
        $this->assertSame(1, DB::table('resenas')->count());
        $this->actingAs($this->admin)->deleteJson("/comunidad/resenas/{$id}")->assertOk();
        $this->assertSame([0, 0, 0], [DB::table('resenas')->count(), DB::table('comentarios')->count(), DB::table('me_gusta')->count()]);
        $this->actingAs($this->admin)->deleteJson("/comunidad/resenas/{$id}")->assertNotFound();
    }

    public function test_los_administradores_borran_comentarios_ajenos_y_los_usuarios_solo_los_suyos(): void
    {
        $id = $this->resenaDe($this->usuario);
        $comentario = $this->actingAs($this->usuario)->postJson("/comunidad/resenas/{$id}/comentarios", ['texto' => 'Mío'])->json('id');
        $otro = User::factory()->create();

        $this->actingAs($otro)->deleteJson("/comunidad/comentarios/{$comentario}")->assertForbidden();
        $this->actingAs($this->admin)->deleteJson("/comunidad/comentarios/{$comentario}")->assertOk();
        $this->assertSame(0, DB::table('comentarios')->count());
    }

    public function test_eliminar_usuarios_respeta_la_jerarquia(): void
    {
        Storage::fake('local');
        $this->actingAs($this->usuario)->post('/comunidad/perfil', ['avatar' => UploadedFile::fake()->createWithContent('a.gif', base64_decode('R0lGODlhAQABAIAAAAAAAP///yH5BAEAAAAALAAAAAABAAEAAAIBRAA7'))])->assertOk();
        $ruta = $this->usuario->fresh()->avatar;
        Storage::disk('local')->assertExists($ruta);
        $this->resenaDe($this->usuario);

        $this->actingAs($this->usuario)->deleteJson("/comunidad/admin/usuarios/{$this->admin->id}")->assertForbidden();
        $this->actingAs($this->admin)->deleteJson("/comunidad/admin/usuarios/{$this->admin->id}")->assertUnprocessable();   // ni a sí mismo
        $this->actingAs($this->admin)->deleteJson("/comunidad/admin/usuarios/{$this->superadmin->id}")->assertForbidden();
        $otroAdmin = User::factory()->create(['rol' => 'admin']);
        $this->actingAs($this->admin)->deleteJson("/comunidad/admin/usuarios/{$otroAdmin->id}")->assertForbidden();   // un admin no toca a otro admin
        $this->actingAs($this->admin)->deleteJson('/comunidad/admin/usuarios/99999')->assertNotFound();

        $this->actingAs($this->admin)->deleteJson("/comunidad/admin/usuarios/{$this->usuario->id}")->assertOk();
        $this->assertNull(User::find($this->usuario->id));
        $this->assertSame(0, DB::table('resenas')->count(), 'sus reseñas se van con él');
        Storage::disk('local')->assertMissing($ruta);

        $this->actingAs($this->superadmin)->deleteJson("/comunidad/admin/usuarios/{$otroAdmin->id}")->assertOk();   // el superadmin sí puede con un admin
        $this->actingAs($this->superadmin)->deleteJson("/comunidad/admin/usuarios/{$this->superadmin->id}")->assertUnprocessable();
        $this->assertNotNull(User::find($this->superadmin->id));
    }

    public function test_solo_el_superadmin_designa_y_retira_administradores(): void
    {
        $this->actingAs($this->admin)->putJson("/comunidad/admin/usuarios/{$this->usuario->id}/admin")->assertForbidden();
        $this->actingAs($this->usuario)->putJson("/comunidad/admin/usuarios/{$this->usuario->id}/admin")->assertForbidden();

        $this->actingAs($this->superadmin)->putJson("/comunidad/admin/usuarios/{$this->usuario->id}/admin")->assertOk()->assertJsonPath('usuario.rol', 'admin');
        $this->actingAs($this->usuario->fresh())->getJson('/comunidad/usuario')->assertJsonPath('usuario.puede_administrar', true);
        $this->actingAs($this->admin)->deleteJson("/comunidad/admin/usuarios/{$this->usuario->id}/admin")->assertForbidden();
        $this->actingAs($this->superadmin)->deleteJson("/comunidad/admin/usuarios/{$this->usuario->id}/admin")->assertOk()->assertJsonPath('usuario.rol', 'usuario');
        $this->actingAs($this->usuario->fresh())->getJson('/comunidad/usuario')->assertJsonPath('usuario.puede_administrar', false);

        $this->actingAs($this->superadmin)->putJson("/comunidad/admin/usuarios/{$this->superadmin->id}/admin")->assertUnprocessable();
        $this->actingAs($this->superadmin)->deleteJson("/comunidad/admin/usuarios/{$this->superadmin->id}/admin")->assertUnprocessable();
        $this->actingAs($this->superadmin)->putJson('/comunidad/admin/usuarios/99999/admin')->assertNotFound();
    }

    public function test_la_pelicula_destacada_es_publica_y_solo_la_cambia_el_superadmin(): void
    {
        auth()->logout();
        $this->getJson('/comunidad/destacada')->assertOk()->assertJsonPath('destacada', null);

        $this->actingAs($this->admin)->putJson('/comunidad/admin/destacada', ['id' => 550])->assertForbidden();
        $this->actingAs($this->usuario)->deleteJson('/comunidad/admin/destacada')->assertForbidden();
        foreach ([['id' => 'x'], ['id' => 0], ['id' => -5], []] as $malo) {
            $this->actingAs($this->superadmin)->putJson('/comunidad/admin/destacada', $malo)->assertUnprocessable();
        }
        $this->actingAs($this->superadmin)->putJson('/comunidad/admin/destacada', ['id' => 550])->assertOk()->assertJsonPath('destacada.id', 550);
        $this->actingAs($this->superadmin)->putJson('/comunidad/admin/destacada', ['id' => 27205])->assertOk();
        auth()->logout();
        $this->getJson('/comunidad/destacada')->assertJsonPath('destacada.id', 27205);
        $this->assertSame(1, DB::table('ajustes_sitio')->count());

        $this->actingAs($this->superadmin)->deleteJson('/comunidad/admin/destacada')->assertOk()->assertJsonPath('destacada', null);
        $this->assertSame(0, DB::table('ajustes_sitio')->count());
    }

    public function test_los_administradores_buscan_usuarios_y_ven_su_rol(): void
    {
        $this->actingAs($this->usuario)->getJson('/comunidad/admin/usuarios?q=Ad')->assertForbidden();
        $this->actingAs($this->admin)->getJson('/comunidad/admin/usuarios?q=A')->assertUnprocessable();
        $r = $this->actingAs($this->admin)->getJson('/comunidad/admin/usuarios?q=Lord')->assertOk();
        $r->assertJsonCount(1, 'usuarios')->assertJsonPath('usuarios.0.rol', 'superadmin')->assertJsonPath('usuarios.0.email', 'Lord@Example.com');
        $this->actingAs($this->admin)->getJson('/comunidad/admin/usuarios?q=%25%25')->assertOk()->assertJsonCount(0, 'usuarios');   // los comodines se escapan
        $this->actingAs($this->superadmin)->getJson('/comunidad/admin/usuarios?q=Adm')->assertJsonPath('usuarios.0.rol', 'admin');
    }
}
