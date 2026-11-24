<?php

namespace App\Http\Controllers;

use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/** Comentarios y «me gusta» de las reseñas. Leer es público; escribir exige sesión y solo quien comenta puede borrar su comentario. */
class InteraccionesResenasController extends Controller
{
    private const MAX_COMENTARIOS_POR_RESENA = 300;

    private function comprobarResena(int $id): void
    {
        abort_unless(DB::table('resenas')->where('id', $id)->exists(), 404);
    }

    private function totales(int $resenaId, ?int $usuarioId): array
    {
        return [
            'me_gusta' => DB::table('me_gusta')->where('resena_id', $resenaId)->count(),
            'yo_me_gusta' => $usuarioId !== null && DB::table('me_gusta')->where('resena_id', $resenaId)->where('user_id', $usuarioId)->exists(),
            'comentarios' => DB::table('comentarios')->where('resena_id', $resenaId)->count(),
        ];
    }

    public function comentarios(Request $request, int $id): JsonResponse
    {
        $this->comprobarResena($id);
        $yo = $request->user()?->id;
        $filas = DB::table('comentarios')->join('users', 'users.id', '=', 'comentarios.user_id')
            ->where('comentarios.resena_id', $id)->orderBy('comentarios.id')->limit(self::MAX_COMENTARIOS_POR_RESENA)
            ->get(['comentarios.id', 'comentarios.texto', 'comentarios.created_at', 'users.id as usuario_id', 'users.name as usuario_nombre', 'users.avatar']);

        return response()->json(['comentarios' => $filas->map(fn (object $fila): array => [
            'id' => $fila->id, 'texto' => $fila->texto, 'fecha' => $fila->created_at,
            'usuario' => ['id' => $fila->usuario_id, 'name' => $fila->usuario_nombre, 'avatar_url' => User::urlImagen($fila->avatar)],
            'mio' => $fila->usuario_id === $yo,
        ])->values()]);
    }

    public function comentar(Request $request, int $id): JsonResponse
    {
        $this->comprobarResena($id);
        $datos = $request->validate(['texto' => ['required', 'string', 'max:500']]);
        $texto = trim($datos['texto']);
        abort_if($texto === '', 422, 'Escribe un comentario.');
        abort_if(DB::table('comentarios')->where('resena_id', $id)->count() >= self::MAX_COMENTARIOS_POR_RESENA, 422, 'Esta reseña ya tiene el máximo de comentarios.');
        $comentarioId = DB::table('comentarios')->insertGetId(['resena_id' => $id, 'user_id' => $request->user()->id, 'texto' => $texto, 'created_at' => now(), 'updated_at' => now()]);

        return response()->json(['id' => $comentarioId, ...$this->totales($id, $request->user()->id)], 201);
    }

    public function borrarComentario(Request $request, int $id): JsonResponse
    {
        $comentario = DB::table('comentarios')->where('id', $id)->first();
        abort_if($comentario === null, 404);
        abort_unless($comentario->user_id === $request->user()->id || $request->user()->esAdmin(), 403, 'Solo puedes borrar tus propios comentarios.');
        DB::table('comentarios')->where('id', $id)->delete();

        return response()->json($this->totales($comentario->resena_id, $request->user()->id));
    }

    public function darMeGusta(Request $request, int $id): JsonResponse
    {
        $this->comprobarResena($id);
        DB::table('me_gusta')->insertOrIgnore(['resena_id' => $id, 'user_id' => $request->user()->id, 'created_at' => now(), 'updated_at' => now()]);

        return response()->json($this->totales($id, $request->user()->id));
    }

    public function quitarMeGusta(Request $request, int $id): JsonResponse
    {
        $this->comprobarResena($id);
        DB::table('me_gusta')->where('resena_id', $id)->where('user_id', $request->user()->id)->delete();

        return response()->json($this->totales($id, $request->user()->id));
    }
}
