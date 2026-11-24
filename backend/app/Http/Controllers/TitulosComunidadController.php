<?php

namespace App\Http\Controllers;

use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Lo que la comunidad sabe de cada título: visitas, nota de las reseñas, qué amigos lo han reseñado, lo que cada usuario ha visto
 * y la actividad reciente de sus amigos (amigos = usuarios que se siguen mutuamente).
 */
class TitulosComunidadController extends Controller
{
    private const CLAVE = '/^(tmdb|anime)-(pelicula|serie)-[A-Za-z0-9_-]{1,80}$/';

    private const MARCA = '/^(|T\d{1,3}E\d{1,4})$/';

    private const VENTANA_VISITA = 3600;

    /**
     * Cuenta una visita (como mucho una por hora y sesión para que recargar no la infle) y devuelve el resumen del título.
     */
    public function visita(Request $request, string $clave): JsonResponse
    {
        $this->validarClave($clave);
        $vistas = $request->session()->get('visitas', []);
        $ahora = time();
        if (($ahora - ($vistas[$clave] ?? 0)) > self::VENTANA_VISITA) {
            DB::table('visitas')->insertOrIgnore(['clave' => $clave, 'total' => 0, 'created_at' => now(), 'updated_at' => now()]);
            DB::table('visitas')->where('clave', $clave)->update(['total' => DB::raw('total + 1'), 'updated_at' => now()]);
            $vistas = array_slice([...array_filter($vistas, fn (int $momento): bool => ($ahora - $momento) <= self::VENTANA_VISITA), $clave => $ahora], -50, null, true);
            $request->session()->put('visitas', $vistas);
        }

        return $this->resumen($request, $clave);
    }

    public function resumenTitulo(Request $request, string $clave): JsonResponse
    {
        $this->validarClave($clave);

        return $this->resumen($request, $clave);
    }

    public function vistos(Request $request): JsonResponse
    {
        return response()->json(['vistos' => DB::table('vistos')->where('user_id', $request->user()->id)->orderByDesc('id')->get(['clave', 'marca'])]);
    }

    public function marcarVisto(Request $request, string $clave): JsonResponse
    {
        $this->validarClave($clave);
        $marca = $request->validate(['marca' => ['nullable', 'string', 'regex:'.self::MARCA]])['marca'] ?? '';
        DB::table('vistos')->insertOrIgnore(['user_id' => $request->user()->id, 'clave' => $clave, 'marca' => $marca, 'created_at' => now(), 'updated_at' => now()]);

        return response()->json(['visto' => true]);
    }

    public function quitarVisto(Request $request, string $clave): JsonResponse
    {
        $this->validarClave($clave);
        $marca = $request->validate(['marca' => ['nullable', 'string', 'regex:'.self::MARCA]])['marca'] ?? '';
        DB::table('vistos')->where('user_id', $request->user()->id)->where('clave', $clave)->where('marca', $marca)->delete();

        return response()->json(['visto' => false]);
    }

    /** Copia a la cuenta lo marcado como visto en el navegador antes de iniciar sesión. */
    public function importarVistos(Request $request): JsonResponse
    {
        $datos = $request->validate([
            'vistos' => ['present', 'array', 'max:500'],
            'vistos.*.clave' => ['required', 'string', 'regex:'.self::CLAVE],
            'vistos.*.marca' => ['nullable', 'string', 'regex:'.self::MARCA],
        ]);
        $filas = array_map(fn (array $visto): array => ['user_id' => $request->user()->id, 'clave' => $visto['clave'], 'marca' => $visto['marca'] ?? '', 'created_at' => now(), 'updated_at' => now()], $datos['vistos']);
        if ($filas) {
            DB::table('vistos')->insertOrIgnore($filas);
        }

        return $this->vistos($request);
    }

    /** Reseñas y títulos añadidos a listas por los amigos del usuario, lo más reciente primero. */
    public function actividad(Request $request): JsonResponse
    {
        $amigos = $this->amigos($request->user()->id);
        if ($amigos->isEmpty()) {
            return response()->json(['actividad' => []]);
        }
        $usuarios = User::query()->whereIn('id', $amigos)->get()->keyBy('id');
        $persona = fn (int $id): array => ['id' => $id, 'name' => $usuarios[$id]->name, 'avatar_url' => $usuarios[$id]->avatar_url];

        $resenas = DB::table('resenas')->whereIn('user_id', $amigos)->orderByDesc('updated_at')->limit(15)->get()->map(fn (object $r): array => [
            'tipo' => 'resena', 'usuario' => $persona($r->user_id), 'clave' => $r->pelicula_id, 'titulo' => $r->pelicula_titulo, 'poster' => $r->pelicula_poster,
            'puntuacion' => $r->puntuacion, 'texto' => $r->texto, 'spoiler' => (bool) $r->spoiler, 'lista' => null, 'fecha' => $r->updated_at,
        ]);
        $listas = DB::table('lista_elementos')->join('listas', 'listas.id', '=', 'lista_elementos.lista_id')->whereIn('listas.user_id', $amigos)
            ->orderByDesc('lista_elementos.created_at')->limit(15)
            ->get(['listas.user_id', 'listas.nombre as lista', 'lista_elementos.clave', 'lista_elementos.titulo', 'lista_elementos.poster', 'lista_elementos.created_at'])
            ->map(fn (object $e): array => [
                'tipo' => 'lista', 'usuario' => $persona($e->user_id), 'clave' => $e->clave, 'titulo' => $e->titulo, 'poster' => $e->poster,
                'puntuacion' => null, 'texto' => null, 'spoiler' => false, 'lista' => $e->lista, 'fecha' => $e->created_at,
            ]);

        return response()->json(['actividad' => $resenas->concat($listas)->sortByDesc('fecha')->take(20)->values()]);
    }

    private function resumen(Request $request, string $clave): JsonResponse
    {
        $resenas = DB::table('resenas')->where('pelicula_id', $clave)->selectRaw('count(*) as total, avg(puntuacion) as media')->first();
        $amigos = collect();
        if ($request->user()) {
            $ids = $this->amigos($request->user()->id);
            $amigos = DB::table('resenas')->join('users', 'users.id', '=', 'resenas.user_id')->where('resenas.pelicula_id', $clave)->whereIn('resenas.user_id', $ids)
                ->orderByDesc('resenas.puntuacion')->limit(8)->get(['users.id', 'users.name', 'users.avatar', 'resenas.puntuacion'])
                ->map(fn (object $a): array => ['id' => $a->id, 'name' => $a->name, 'avatar_url' => User::urlImagen($a->avatar), 'puntuacion' => $a->puntuacion]);
        }

        return response()->json([
            'visitas' => (int) DB::table('visitas')->where('clave', $clave)->value('total'),
            'resenas' => ['total' => (int) $resenas->total, 'media' => $resenas->total ? round((float) $resenas->media, 1) : null],
            'amigos' => $amigos->values(),
        ]);
    }

    /**
     * @return Collection<int, int>
     */
    private function amigos(int $usuarioId): Collection
    {
        return DB::table('seguimientos as a')
            ->join('seguimientos as b', fn ($union) => $union->on('a.seguido_id', '=', 'b.seguidor_id')->on('a.seguidor_id', '=', 'b.seguido_id'))
            ->where('a.seguidor_id', $usuarioId)->pluck('a.seguido_id');
    }

    private function validarClave(string $clave): void
    {
        abort_unless(preg_match(self::CLAVE, $clave) === 1, 404);
    }
}
