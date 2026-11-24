<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class ListasColaborativasTest extends TestCase
{
    use RefreshDatabase;

    private const ELEMENTO = ['clave' => 'tmdb-pelicula-27205', 'titulo' => 'Origen'];

    private User $ana;

    private User $beto;

    private int $lista;

    protected function setUp(): void
    {
        parent::setUp();
        $this->ana = User::factory()->create(['name' => 'Ana']);
        $this->beto = User::factory()->create(['name' => 'Beto']);
        $this->lista = $this->actingAs($this->ana)->postJson('/comunidad/listas', ['nombre' => 'Para ver en pareja'])->assertCreated()->json('lista.id');
    }

    private function invitarYAceptar(User $invitado): void
    {
        $this->actingAs($this->ana)->postJson("/comunidad/listas/{$this->lista}/colaboradores", ['usuario_id' => $invitado->id])->assertCreated();
        $this->actingAs($invitado)->postJson("/comunidad/invitaciones/{$this->lista}/aceptar")->assertOk();
    }

    public function test_quien_crea_la_lista_invita_y_la_persona_invitada_la_ve_como_pendiente(): void
    {
        $this->actingAs($this->ana)->postJson("/comunidad/listas/{$this->lista}/colaboradores", ['usuario_id' => $this->beto->id])
            ->assertCreated()->assertJsonPath('invitado.name', 'Beto')->assertJsonPath('estado', 'pendiente');

        $this->actingAs($this->beto)->getJson('/comunidad/invitaciones')->assertOk()->assertJsonCount(1, 'invitaciones')
            ->assertJsonPath('invitaciones.0.lista_id', $this->lista)->assertJsonPath('invitaciones.0.nombre', 'Para ver en pareja')->assertJsonPath('invitaciones.0.propietario.name', 'Ana');
        $this->actingAs($this->beto)->getJson('/comunidad/notificaciones')->assertJsonPath('notificaciones.0.tipo', 'invitacion')
            ->assertJsonPath('notificaciones.0.titulo', 'Para ver en pareja')->assertJsonPath('notificaciones.0.actor.name', 'Ana');
        // Sin aceptar todavía no es colaborador: la lista no aparece entre las suyas y no puede tocarla.
        $this->actingAs($this->beto)->getJson('/comunidad/listas')->assertJsonMissing(['nombre' => 'Para ver en pareja']);
        $this->actingAs($this->beto)->putJson("/comunidad/listas/{$this->lista}/elementos", self::ELEMENTO)->assertNotFound();
    }

    public function test_el_colaborador_anade_y_quita_titulos_pero_no_gestiona_la_lista(): void
    {
        $this->invitarYAceptar($this->beto);

        $this->actingAs($this->beto)->putJson("/comunidad/listas/{$this->lista}/elementos", self::ELEMENTO)->assertOk()
            ->assertJsonPath('lista.rol', 'colaborador')->assertJsonPath('lista.elementos.0.titulo', 'Origen')->assertJsonPath('lista.propietario.name', 'Ana');
        $this->actingAs($this->ana)->getJson('/comunidad/listas')->assertJsonPath('listas.1.elementos.0.titulo', 'Origen')->assertJsonPath('listas.1.rol', 'propietario');
        $this->actingAs($this->beto)->getJson('/comunidad/listas')->assertJsonPath('listas.1.nombre', 'Para ver en pareja')->assertJsonPath('listas.1.rol', 'colaborador');

        // No puede renombrar, borrar, invitar ni quitar a otras personas.
        $this->actingAs($this->beto)->patchJson("/comunidad/listas/{$this->lista}", ['nombre' => 'Mía ahora'])->assertForbidden();
        $this->actingAs($this->beto)->deleteJson("/comunidad/listas/{$this->lista}")->assertForbidden();
        $carla = User::factory()->create();
        $this->actingAs($this->beto)->postJson("/comunidad/listas/{$this->lista}/colaboradores", ['usuario_id' => $carla->id])->assertForbidden();
        $this->actingAs($this->beto)->deleteJson("/comunidad/listas/{$this->lista}/colaboradores/{$this->ana->id}")->assertForbidden();
        $this->assertSame('Para ver en pareja', DB::table('listas')->where('id', $this->lista)->value('nombre'));

        $this->actingAs($this->beto)->deleteJson("/comunidad/listas/{$this->lista}/elementos/".self::ELEMENTO['clave'])->assertOk()->assertJsonCount(0, 'lista.elementos');
    }

    public function test_quien_no_tiene_relacion_con_la_lista_no_puede_ni_verla_editar(): void
    {
        $extra = User::factory()->create();
        $this->actingAs($extra)->putJson("/comunidad/listas/{$this->lista}/elementos", self::ELEMENTO)->assertNotFound();
        $this->actingAs($extra)->patchJson("/comunidad/listas/{$this->lista}", ['nombre' => 'x'])->assertNotFound();
        $this->actingAs($extra)->postJson("/comunidad/listas/{$this->lista}/colaboradores", ['usuario_id' => $extra->id])->assertForbidden();
        $this->actingAs($extra)->postJson("/comunidad/invitaciones/{$this->lista}/aceptar")->assertNotFound();
        $this->actingAs($extra)->deleteJson("/comunidad/listas/{$this->lista}/colaboradores/{$this->ana->id}")->assertForbidden();
        $this->assertSame(0, DB::table('lista_elementos')->count());
    }

    public function test_la_invitacion_se_acepta_o_se_rechaza_solo_una_vez_y_solo_la_persona_invitada(): void
    {
        $this->actingAs($this->ana)->postJson("/comunidad/listas/{$this->lista}/colaboradores", ['usuario_id' => $this->beto->id])->assertCreated();
        $this->actingAs($this->ana)->postJson("/comunidad/invitaciones/{$this->lista}/aceptar")->assertNotFound();   // no es suya
        $this->actingAs($this->beto)->deleteJson("/comunidad/invitaciones/{$this->lista}")->assertOk();
        $this->actingAs($this->beto)->deleteJson("/comunidad/invitaciones/{$this->lista}")->assertNotFound();
        $this->actingAs($this->beto)->postJson("/comunidad/invitaciones/{$this->lista}/aceptar")->assertNotFound();
        $this->assertSame(0, DB::table('notificaciones')->where('user_id', $this->beto->id)->count());

        // Tras rechazar se puede volver a invitar y vuelve a avisar.
        $this->actingAs($this->ana)->postJson("/comunidad/listas/{$this->lista}/colaboradores", ['usuario_id' => $this->beto->id])->assertCreated();
        $this->actingAs($this->beto)->getJson('/comunidad/notificaciones')->assertJsonPath('no_leidas', 1);
        $this->actingAs($this->beto)->postJson("/comunidad/invitaciones/{$this->lista}/aceptar")->assertOk();
        $this->actingAs($this->beto)->postJson("/comunidad/invitaciones/{$this->lista}/aceptar")->assertNotFound();
        $this->actingAs($this->beto)->getJson('/comunidad/notificaciones')->assertJsonPath('no_leidas', 0);
    }

    public function test_reglas_de_la_invitacion(): void
    {
        $url = "/comunidad/listas/{$this->lista}/colaboradores";
        $this->actingAs($this->ana)->postJson($url, ['usuario_id' => $this->ana->id])->assertUnprocessable();
        $this->actingAs($this->ana)->postJson($url, ['usuario_id' => 99999])->assertUnprocessable();
        $this->actingAs($this->ana)->postJson($url, [])->assertUnprocessable();
        $this->actingAs($this->ana)->postJson($url, ['usuario_id' => $this->beto->id])->assertCreated();
        $this->actingAs($this->ana)->postJson($url, ['usuario_id' => $this->beto->id])->assertUnprocessable();   // pendiente
        $this->actingAs($this->beto)->postJson("/comunidad/invitaciones/{$this->lista}/aceptar")->assertOk();
        $this->actingAs($this->ana)->postJson($url, ['usuario_id' => $this->beto->id])->assertUnprocessable();   // ya colabora

        $principal = DB::table('listas')->where('user_id', $this->ana->id)->where('principal', true)->value('id');
        $this->actingAs($this->ana)->getJson('/comunidad/listas');   // crea «Mi lista»
        $principal = DB::table('listas')->where('user_id', $this->ana->id)->where('principal', true)->value('id');
        $this->actingAs($this->ana)->postJson("/comunidad/listas/{$principal}/colaboradores", ['usuario_id' => $this->beto->id])->assertUnprocessable();

        foreach (User::factory()->count(9)->create() as $otro) {
            $this->actingAs($this->ana)->postJson($url, ['usuario_id' => $otro->id])->assertCreated();
        }
        $this->actingAs($this->ana)->postJson($url, ['usuario_id' => User::factory()->create()->id])->assertUnprocessable();   // tope de 10
    }

    public function test_retirar_colaboradores_y_salir_de_la_lista(): void
    {
        $this->invitarYAceptar($this->beto);
        $carla = User::factory()->create();
        $this->actingAs($this->ana)->postJson("/comunidad/listas/{$this->lista}/colaboradores", ['usuario_id' => $carla->id])->assertCreated();

        // Cancelar una invitación pendiente quita también su aviso.
        $this->actingAs($this->ana)->deleteJson("/comunidad/listas/{$this->lista}/colaboradores/{$carla->id}")->assertOk();
        $this->assertSame(0, DB::table('notificaciones')->where('user_id', $carla->id)->count());
        $this->actingAs($this->ana)->deleteJson("/comunidad/listas/{$this->lista}/colaboradores/{$carla->id}")->assertNotFound();

        // Beto sale por su cuenta: pierde el acceso.
        $this->actingAs($this->beto)->deleteJson("/comunidad/listas/{$this->lista}/colaboradores/{$this->beto->id}")->assertOk();
        $this->actingAs($this->beto)->putJson("/comunidad/listas/{$this->lista}/elementos", self::ELEMENTO)->assertNotFound();
        $this->invitarYAceptar($this->beto);
        $this->actingAs($this->ana)->deleteJson("/comunidad/listas/{$this->lista}/colaboradores/{$this->beto->id}")->assertOk();
        $this->actingAs($this->beto)->putJson("/comunidad/listas/{$this->lista}/elementos", self::ELEMENTO)->assertNotFound();
    }

    public function test_los_perfiles_muestran_la_lista_compartida_y_solo_el_propietario_ve_las_invitaciones_pendientes(): void
    {
        $this->invitarYAceptar($this->beto);
        $carla = User::factory()->create(['name' => 'Carla']);
        $this->actingAs($this->ana)->postJson("/comunidad/listas/{$this->lista}/colaboradores", ['usuario_id' => $carla->id])->assertCreated();

        $conPendiente = fn (User $miradaPor, User $perfilDe) => collect($this->actingAs($miradaPor)->getJson("/comunidad/usuarios/{$perfilDe->id}")->assertOk()->json('perfil.listas'))->firstWhere('id', $this->lista);

        $visto = $conPendiente($this->beto, $this->beto);   // el perfil de Beto muestra la lista en la que colabora
        $this->assertSame('colaborador', $visto['rol']);
        $this->assertSame(['Beto'], array_column($visto['colaboradores'], 'name'));
        $this->assertSame(['Beto', 'Carla'], array_column($conPendiente($this->ana, $this->ana)['colaboradores'], 'name'));
        $this->assertSame(['Beto'], array_column($conPendiente(User::factory()->create(), $this->ana)['colaboradores'], 'name'));
        auth()->logout();
        $this->assertSame(['Beto'], array_column(collect($this->getJson("/comunidad/usuarios/{$this->ana->id}")->json('perfil.listas'))->firstWhere('id', $this->lista)['colaboradores'], 'name'));
    }

    public function test_hace_falta_sesion_y_al_borrar_la_lista_se_van_sus_miembros(): void
    {
        $this->invitarYAceptar($this->beto);
        $this->actingAs($this->ana)->deleteJson("/comunidad/listas/{$this->lista}")->assertOk();
        $this->assertSame(0, DB::table('lista_colaboradores')->count());
        auth()->logout();
        $this->getJson('/comunidad/invitaciones')->assertUnauthorized();
        $this->postJson("/comunidad/listas/{$this->lista}/colaboradores", ['usuario_id' => 1])->assertUnauthorized();
        $this->postJson("/comunidad/invitaciones/{$this->lista}/aceptar")->assertUnauthorized();
    }
}
