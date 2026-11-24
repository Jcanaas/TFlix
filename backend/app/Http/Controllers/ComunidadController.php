<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Servicios\Avisos;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rules\Password;

class ComunidadController extends Controller
{
    public function csrf(Request $request): JsonResponse
    {
        return response()->json(['csrf_token' => $request->session()->token()]);
    }

    public function registro(Request $request): JsonResponse
    {
        $datos = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'email', 'max:255', 'unique:users,email'],
            'password' => ['required', 'confirmed', Password::min(8)],
        ]);
        $usuario = User::create($datos);
        Auth::login($usuario);
        $request->session()->regenerate();

        return response()->json(['usuario' => $usuario], 201);
    }

    public function inicio(Request $request): JsonResponse
    {
        $datos = $request->validate([
            'email' => ['required', 'email', 'max:255'],
            'password' => ['required', 'string'],
        ]);
        if (! Auth::attempt($datos)) {
            return response()->json(['message' => 'Credenciales incorrectas.'], 422);
        }
        $request->session()->regenerate();

        return response()->json(['usuario' => $request->user()]);
    }

    public function usuario(Request $request): JsonResponse
    {
        $usuario = $request->user();

        return response()->json(['usuario' => $usuario === null ? null : [...$usuario->toArray(), 'puede_administrar' => $usuario->esAdmin(), 'rol' => $usuario->rolEfectivo()]]);
    }

    public function cierre(Request $request): JsonResponse
    {
        Auth::logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return response()->json(['message' => 'Sesión cerrada.']);
    }

    public function resenas(Request $request, string $pelicula): JsonResponse
    {
        $yo = $request->user()?->id;
        $resenas = DB::table('resenas')->join('users', 'users.id', '=', 'resenas.user_id')
            ->where('resenas.pelicula_id', $pelicula)
            ->select('resenas.id', 'resenas.pelicula_id', 'resenas.spoiler', 'resenas.titulo', 'resenas.puntuacion', 'resenas.texto', 'resenas.created_at', 'resenas.updated_at', 'users.id as usuario_id', 'users.name as usuario_nombre', 'users.avatar')
            ->orderByDesc('resenas.updated_at')->orderByDesc('resenas.id')->get()
            ->map(function (object $resena) use ($yo): object {
                $resena->usuario_avatar = User::urlImagen($resena->avatar);
                $resena->spoiler = (bool) $resena->spoiler;
                unset($resena->avatar);
                $resena->me_gusta = DB::table('me_gusta')->where('resena_id', $resena->id)->count();
                $resena->yo_me_gusta = $yo !== null && DB::table('me_gusta')->where('resena_id', $resena->id)->where('user_id', $yo)->exists();
                $resena->comentarios = DB::table('comentarios')->where('resena_id', $resena->id)->count();

                return $resena;
            });

        return response()->json(['resenas' => $resenas]);
    }

    public function guardarResena(Request $request, string $pelicula): JsonResponse
    {
        $datos = $request->validate([
            'titulo' => ['required', 'string', 'max:255'],
            'puntuacion' => ['required', 'integer', 'between:1,5'],
            'texto' => ['required', 'string', 'max:5000'],
            'pelicula_titulo' => ['nullable', 'string', 'max:255'],
            'pelicula_poster' => ['nullable', 'string', 'max:255', 'regex:/^(\/[A-Za-z0-9_-]+\.(jpg|jpeg|png|webp)|https:\/\/media\.kitsu\.(io|app)\/[A-Za-z0-9_.\/-]+)$/i'],
        ]);
        $esNueva = ! DB::table('resenas')->where('user_id', $request->user()->id)->where('pelicula_id', $pelicula)->exists();
        DB::table('resenas')->upsert([[
            'user_id' => $request->user()->id, 'pelicula_id' => $pelicula,
            ...$datos, 'pelicula_titulo' => $datos['pelicula_titulo'] ?? null, 'pelicula_poster' => $datos['pelicula_poster'] ?? null,
            'created_at' => now(), 'updated_at' => now(),
        ]], ['user_id', 'pelicula_id'], ['titulo', 'puntuacion', 'texto', 'pelicula_titulo', 'pelicula_poster', 'updated_at']);

        if ($esNueva) {
            Avisos::resenaNueva($request->user()->id, $pelicula, $datos['pelicula_titulo'] ?? null);
        }

        return response()->json(['resena' => DB::table('resenas')->where('user_id', $request->user()->id)->where('pelicula_id', $pelicula)->first()]);
    }

    public function borrarResena(Request $request, string $pelicula): JsonResponse
    {
        DB::table('resenas')->where('user_id', $request->user()->id)->where('pelicula_id', $pelicula)->delete();

        return response()->json(['message' => 'Reseña eliminada.']);
    }

    public function favoritos(Request $request): JsonResponse
    {
        return response()->json(['favoritos' => DB::table('favoritos')->where('user_id', $request->user()->id)->orderByDesc('id')->get()]);
    }

    public function guardarFavorito(Request $request, string $pelicula): JsonResponse
    {
        $datos = $request->validate(['titulo' => ['required', 'string', 'max:255']]);
        DB::table('favoritos')->upsert([[
            'user_id' => $request->user()->id, 'pelicula_id' => $pelicula,
            ...$datos, 'created_at' => now(), 'updated_at' => now(),
        ]], ['user_id', 'pelicula_id'], ['titulo', 'updated_at']);

        return response()->json(['favorito' => DB::table('favoritos')->where('user_id', $request->user()->id)->where('pelicula_id', $pelicula)->first()]);
    }

    public function borrarFavorito(Request $request, string $pelicula): JsonResponse
    {
        DB::table('favoritos')->where('user_id', $request->user()->id)->where('pelicula_id', $pelicula)->delete();

        return response()->json(['message' => 'Favorito eliminado.']);
    }
}
