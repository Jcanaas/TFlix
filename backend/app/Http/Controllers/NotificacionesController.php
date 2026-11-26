<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Servicios\Avisos;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/** Avisos de la persona que ha iniciado sesión: nadie más puede leerlos ni marcarlos. */
class NotificacionesController extends Controller
{
    private const POR_PAGINA = 30;

    private const COLUMNAS = ['notificaciones.id', 'notificaciones.tipo', 'notificaciones.clave', 'notificaciones.titulo', 'notificaciones.leida_at', 'notificaciones.created_at', 'users.id as actor_id', 'users.name as actor_nombre', 'users.avatar as actor_avatar'];

    /** @return array<string, mixed> */
    private function formato(object $fila): array
    {
        return [
            'id' => $fila->id, 'tipo' => $fila->tipo, 'clave' => $fila->clave === '' ? null : $fila->clave, 'titulo' => $fila->titulo,
            'leida' => $fila->leida_at !== null, 'fecha' => $fila->created_at,
            'actor' => ['id' => $fila->actor_id, 'name' => $fila->actor_nombre, 'avatar_url' => User::urlImagen($fila->actor_avatar)],
        ];
    }

    private function consulta(int $usuarioId): Builder
    {
        return DB::table('notificaciones')->join('users', 'users.id', '=', 'notificaciones.actor_id')->where('notificaciones.user_id', $usuarioId);
    }

    public function indice(Request $request): JsonResponse
    {
        $usuarioId = $request->user()->id;
        $filas = $this->consulta($usuarioId)->orderByDesc('notificaciones.id')->limit(self::POR_PAGINA)->get(self::COLUMNAS);

        return response()->json([
            'notificaciones' => $filas->map(fn (object $fila): array => $this->formato($fila))->values(),
            'no_leidas' => DB::table('notificaciones')->where('user_id', $usuarioId)->whereNull('leida_at')->count(),
        ])->header('Cache-Control', 'no-store');
    }

    /** Avisos sin leer posteriores al último que ya conoce el navegador (sondeo ligero para los toasts): del más viejo al más nuevo. */
    public function nuevas(Request $request): JsonResponse
    {
        $datos = $request->validate(['despues' => ['required', 'integer', 'min:0']]);
        $usuarioId = $request->user()->id;
        $filas = $this->consulta($usuarioId)->where('notificaciones.id', '>', $datos['despues'])->whereNull('notificaciones.leida_at')
            ->orderBy('notificaciones.id')->limit(10)->get(self::COLUMNAS);

        return response()->json([
            'notificaciones' => $filas->map(fn (object $fila): array => $this->formato($fila))->values(),
            'no_leidas' => DB::table('notificaciones')->where('user_id', $usuarioId)->whereNull('leida_at')->count(),
        ])->header('Cache-Control', 'no-store');
    }

    public function leer(Request $request, int $id): JsonResponse
    {
        $marcadas = DB::table('notificaciones')->where('id', $id)->where('user_id', $request->user()->id)->exists();
        abort_unless($marcadas, 404);
        DB::table('notificaciones')->where('id', $id)->whereNull('leida_at')->update(['leida_at' => now()]);

        return response()->json(['leida' => true]);
    }

    public function leerTodas(Request $request): JsonResponse
    {
        DB::table('notificaciones')->where('user_id', $request->user()->id)->whereNull('leida_at')->update(['leida_at' => now()]);

        return response()->json(['no_leidas' => 0]);
    }

    /** Mis amigos (seguimiento mutuo), para elegir a quién recomendar un título. */
    public function amigos(Request $request): JsonResponse
    {
        $yo = $request->user()->id;
        $ids = DB::table('seguimientos as a')
            ->join('seguimientos as b', fn ($union) => $union->on('a.seguido_id', '=', 'b.seguidor_id')->on('a.seguidor_id', '=', 'b.seguido_id'))
            ->where('a.seguidor_id', $yo)->pluck('a.seguido_id');

        return response()->json(['amigos' => User::query()->whereIn('id', $ids)->orderBy('name')->get()
            ->map(fn (User $amigo): array => ['id' => $amigo->id, 'name' => $amigo->name, 'avatar_url' => $amigo->avatar_url])->values()])->header('Cache-Control', 'no-store');
    }

    /** Recomienda un título a un amigo: solo se puede a quien te sigue y a quien sigues. */
    public function recomendar(Request $request): JsonResponse
    {
        $datos = $request->validate([
            'clave' => ['required', 'string', 'regex:/^(tmdb|anime)-(pelicula|serie)-[A-Za-z0-9_-]{1,80}$/'],
            'titulo' => ['required', 'string', 'max:255'],
            'amigo_id' => ['required', 'integer', 'exists:users,id'],
        ]);
        $yo = $request->user()->id;
        abort_if($datos['amigo_id'] === $yo, 422, 'No puedes recomendarte un título a ti mismo.');
        abort_unless(Avisos::sonAmigos($yo, $datos['amigo_id']), 403, 'Solo puedes recomendar títulos a tus amigos: personas que te siguen y a las que sigues.');
        Avisos::recomendacion($yo, $datos['amigo_id'], $datos['clave'], trim($datos['titulo']));

        return response()->json(['enviada' => true], 201);
    }
}
