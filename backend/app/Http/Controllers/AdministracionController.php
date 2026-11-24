<?php

namespace App\Http\Controllers;

use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;

/**
 * Moderación. Los administradores marcan reseñas como spoiler, borran reseñas, comentarios y usuarios; el superadmin además designa
 * administradores y la película destacada del inicio. Un administrador nunca puede tocar a otro administrador ni al superadmin.
 * Restablecer contraseñas queda para cuando haya servicio de correo.
 */
class AdministracionController extends Controller
{
    private function exigirAdmin(Request $request): User
    {
        abort_unless($request->user()->esAdmin(), 403, 'Solo los administradores pueden hacer esto.');

        return $request->user();
    }

    private function exigirSuperadmin(Request $request): User
    {
        abort_unless($request->user()->esSuperadmin(), 403, 'Solo el superadmin puede hacer esto.');

        return $request->user();
    }

    private function resena(int $id): object
    {
        $fila = DB::table('resenas')->where('id', $id)->first();
        abort_if($fila === null, 404, 'La reseña ya no existe.');

        return $fila;
    }

    /** @return array<string, mixed> */
    private function fila(User $usuario): array
    {
        return ['id' => $usuario->id, 'name' => $usuario->name, 'email' => $usuario->email, 'avatar_url' => $usuario->avatar_url, 'rol' => $usuario->rolEfectivo()];
    }

    public function marcarSpoiler(Request $request, int $id): JsonResponse
    {
        $this->exigirAdmin($request);
        $this->resena($id);
        DB::table('resenas')->where('id', $id)->update(['spoiler' => true]);

        return response()->json(['spoiler' => true]);
    }

    public function quitarSpoiler(Request $request, int $id): JsonResponse
    {
        $this->exigirAdmin($request);
        $this->resena($id);
        DB::table('resenas')->where('id', $id)->update(['spoiler' => false]);

        return response()->json(['spoiler' => false]);
    }

    public function borrarResena(Request $request, int $id): JsonResponse
    {
        $this->exigirAdmin($request);
        $this->resena($id);
        DB::table('resenas')->where('id', $id)->delete();   // sus comentarios y «me gusta» se van con ella

        return response()->json(['message' => 'Reseña eliminada.']);
    }

    /** Buscar usuarios por nombre o correo (mínimo 2 letras) para gestionarlos. */
    public function usuarios(Request $request): JsonResponse
    {
        $this->exigirAdmin($request);
        $q = trim((string) $request->query('q', ''));
        abort_if(mb_strlen($q) < 2, 422, 'Escribe al menos dos letras.');
        $like = '%'.addcslashes($q, '%_\\').'%';
        $usuarios = User::query()->where(fn ($consulta) => $consulta->where('name', 'like', $like)->orWhere('email', 'like', $like))->orderBy('name')->limit(30)->get();

        return response()->json(['usuarios' => $usuarios->map(fn (User $u): array => $this->fila($u))->values()])->header('Cache-Control', 'no-store');
    }

    public function borrarUsuario(Request $request, int $id): JsonResponse
    {
        $yo = $this->exigirAdmin($request);
        $objetivo = User::query()->find($id);
        abort_if($objetivo === null, 404, 'El usuario ya no existe.');
        abort_if($objetivo->id === $yo->id, 422, 'No puedes eliminar tu propia cuenta desde aquí.');
        abort_if($objetivo->esSuperadmin(), 403, 'El superadmin no se puede eliminar.');
        abort_if($objetivo->esAdmin() && ! $yo->esSuperadmin(), 403, 'Solo el superadmin puede eliminar a un administrador.');
        DB::transaction(function () use ($objetivo): void {
            foreach ([$objetivo->avatar, $objetivo->banner] as $imagen) {
                if ($imagen) {
                    Storage::disk('local')->delete($imagen);
                }
            }
            if (Schema::hasTable('sessions')) {
                DB::table('sessions')->where('user_id', $objetivo->id)->delete();   // cierra sus sesiones abiertas
            }
            $objetivo->delete();   // reseñas, comentarios, listas, avisos… se van en cascada
        });

        return response()->json(['message' => 'Usuario eliminado.']);
    }

    public function hacerAdmin(Request $request, int $id): JsonResponse
    {
        return $this->cambiarRol($request, $id, 'admin');
    }

    public function quitarAdmin(Request $request, int $id): JsonResponse
    {
        return $this->cambiarRol($request, $id, 'usuario');
    }

    private function cambiarRol(Request $request, int $id, string $rol): JsonResponse
    {
        $yo = $this->exigirSuperadmin($request);
        $objetivo = User::query()->find($id);
        abort_if($objetivo === null, 404, 'El usuario ya no existe.');
        abort_if($objetivo->id === $yo->id || $objetivo->esSuperadmin(), 422, 'El superadmin no cambia de rol.');
        $objetivo->rol = $rol;
        $objetivo->save();

        return response()->json(['usuario' => $this->fila($objetivo)]);
    }

    /** Película destacada del inicio: pública para poder pintarla; solo la cambia el superadmin. */
    public function destacada(): JsonResponse
    {
        $valor = DB::table('ajustes_sitio')->where('clave', 'destacada')->value('valor');
        $datos = is_string($valor) ? json_decode($valor, true) : null;

        return response()->json(['destacada' => is_array($datos) && is_int($datos['id'] ?? null) ? ['id' => $datos['id']] : null])->header('Cache-Control', 'no-store');
    }

    public function fijarDestacada(Request $request): JsonResponse
    {
        $this->exigirSuperadmin($request);
        $datos = $request->validate(['id' => ['required', 'integer', 'min:1', 'max:999999999']]);
        DB::table('ajustes_sitio')->upsert([['clave' => 'destacada', 'valor' => json_encode(['id' => $datos['id']]), 'created_at' => now(), 'updated_at' => now()]], ['clave'], ['valor', 'updated_at']);

        return response()->json(['destacada' => ['id' => $datos['id']]]);
    }

    public function quitarDestacada(Request $request): JsonResponse
    {
        $this->exigirSuperadmin($request);
        DB::table('ajustes_sitio')->where('clave', 'destacada')->delete();

        return response()->json(['destacada' => null]);
    }
}
