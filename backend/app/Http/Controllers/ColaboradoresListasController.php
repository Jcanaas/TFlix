<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Servicios\Avisos;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Colaboradores de una lista: quien la creó invita, la persona invitada acepta o rechaza y, ya dentro, puede añadir y quitar títulos
 * (eso lo decide PerfilesController). Gestionar miembros solo le toca a quien creó la lista; cualquiera puede salir de la suya.
 */
class ColaboradoresListasController extends Controller
{
    private const MAX_MIEMBROS = 10;

    private function listaPropia(Request $request, int $lista): object
    {
        $fila = DB::table('listas')->where('id', $lista)->first();
        abort_unless($fila, 404);
        abort_unless($fila->user_id === $request->user()->id, 403, 'Solo quien creó la lista puede gestionar sus miembros.');

        return $fila;
    }

    /** @return array<string, mixed> */
    private function resumenUsuario(User $usuario): array
    {
        return ['id' => $usuario->id, 'name' => $usuario->name, 'avatar_url' => $usuario->avatar_url];
    }

    public function invitar(Request $request, int $lista): JsonResponse
    {
        $fila = $this->listaPropia($request, $lista);
        $datos = $request->validate(['usuario_id' => ['required', 'integer', 'exists:users,id']]);
        abort_if($fila->principal, 422, '«Mi lista» no se puede compartir.');
        abort_if($datos['usuario_id'] === $request->user()->id, 422, 'Ya eres el propietario de la lista.');
        $existente = DB::table('lista_colaboradores')->where('lista_id', $lista)->where('user_id', $datos['usuario_id'])->first();
        abort_if($existente?->estado === 'aceptada', 422, 'Esa persona ya colabora en la lista.');
        abort_if($existente?->estado === 'pendiente', 422, 'Esa persona ya tiene una invitación pendiente.');
        abort_if(DB::table('lista_colaboradores')->where('lista_id', $lista)->count() >= self::MAX_MIEMBROS, 422, 'La lista ya tiene el máximo de colaboradores.');
        DB::table('lista_colaboradores')->insert(['lista_id' => $lista, 'user_id' => $datos['usuario_id'], 'estado' => 'pendiente', 'created_at' => now(), 'updated_at' => now()]);
        Avisos::invitacionALista($request->user()->id, $datos['usuario_id'], $lista, $fila->nombre);

        return response()->json(['invitado' => $this->resumenUsuario(User::findOrFail($datos['usuario_id'])), 'estado' => 'pendiente'], 201);
    }

    /** Quien creó la lista retira a cualquiera (o cancela una invitación); cada persona puede salir de la lista por su cuenta. */
    public function quitar(Request $request, int $lista, int $usuario): JsonResponse
    {
        $fila = DB::table('listas')->where('id', $lista)->first();
        abort_unless($fila, 404);
        abort_unless($fila->user_id === $request->user()->id || $usuario === $request->user()->id, 403, 'Solo quien creó la lista puede quitar a otras personas.');
        abort_unless(DB::table('lista_colaboradores')->where('lista_id', $lista)->where('user_id', $usuario)->delete() > 0, 404);
        Avisos::retirarInvitacion($usuario, $lista);

        return response()->json(['message' => 'Colaborador quitado.']);
    }

    public function invitaciones(Request $request): JsonResponse
    {
        $filas = DB::table('lista_colaboradores as c')->join('listas', 'listas.id', '=', 'c.lista_id')
            ->where('c.user_id', $request->user()->id)->where('c.estado', 'pendiente')->orderByDesc('c.id')
            ->get(['listas.id as lista_id', 'listas.nombre', 'listas.user_id as propietario_id', 'c.created_at']);
        $propietarios = User::query()->whereIn('id', $filas->pluck('propietario_id'))->get()->keyBy('id');

        return response()->json(['invitaciones' => $filas->map(fn (object $fila): array => [
            'lista_id' => $fila->lista_id, 'nombre' => $fila->nombre, 'fecha' => $fila->created_at,
            'propietario' => $this->resumenUsuario($propietarios[$fila->propietario_id]),
        ])->values()])->header('Cache-Control', 'no-store');
    }

    public function aceptar(Request $request, int $lista): JsonResponse
    {
        $cambiadas = DB::table('lista_colaboradores')->where('lista_id', $lista)->where('user_id', $request->user()->id)->where('estado', 'pendiente')
            ->update(['estado' => 'aceptada', 'updated_at' => now()]);
        abort_unless($cambiadas > 0, 404);
        Avisos::retirarInvitacion($request->user()->id, $lista);

        return response()->json(['aceptada' => true]);
    }

    public function rechazar(Request $request, int $lista): JsonResponse
    {
        $borradas = DB::table('lista_colaboradores')->where('lista_id', $lista)->where('user_id', $request->user()->id)->where('estado', 'pendiente')->delete();
        abort_unless($borradas > 0, 404);
        Avisos::retirarInvitacion($request->user()->id, $lista);

        return response()->json(['aceptada' => false]);
    }
}
