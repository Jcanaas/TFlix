<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Servicios\Avisos;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

/**
 * Salas para ver un título con amigos. La sala solo sincroniza la posición y la pausa: cada persona reproduce su propia fuente.
 * ponytail: viven en la caché (6 h desde la última actividad) y se consultan cada 2 s; si hace falta tiempo real o historial, pasar
 * a tablas y a WebSockets (Reverb), que necesitan esquema y una dependencia nuevos.
 */
class SalasController extends Controller
{
    private const TTL_HORAS = 6;

    private const MAX_MIEMBROS = 10;

    private const MAX_MENSAJES = 100;

    private function clave(string $codigo): string
    {
        abort_unless(preg_match('/\A[a-z0-9]{8}\z/', $codigo) === 1, 404);

        return "sala:{$codigo}";
    }

    /** Ejecuta «$accion» con la sala bloqueada y la guarda si devuelve cambios; 404 si no existe o se cerró. */
    private function conSala(string $codigo, callable $accion): mixed
    {
        $clave = $this->clave($codigo);

        try {
            return Cache::lock("{$clave}:cerrojo", 5)->block(3, function () use ($clave, $accion) {
                $sala = Cache::get($clave);
                abort_if($sala === null, 404, 'La sala ya no existe.');
                $resultado = $accion($sala);
                $sala === null ? Cache::forget($clave) : Cache::put($clave, $sala, now()->addHours(self::TTL_HORAS));   // «$sala = null» cierra la sala

                return $resultado;
            });
        } catch (LockTimeoutException) {
            abort(503, 'La sala está ocupada. Vuelve a intentarlo en un momento.', ['Retry-After' => '1']);
        }
    }

    private function miembroDe(array $sala, Request $request): void
    {
        abort_unless(in_array($request->user()->id, $sala['miembros'], true), 404, 'La sala ya no existe.');
    }

    private function ahoraMs(): int
    {
        return (int) (microtime(true) * 1000);
    }

    /** @return array<string, mixed> */
    private function vista(string $codigo, array $sala, Request $request, int $desde = 0): array
    {
        $usuarios = User::query()->whereIn('id', $sala['miembros'])->get()->keyBy('id');

        return [
            'codigo' => $codigo, 'clave' => $sala['clave'], 'titulo' => $sala['titulo'],
            'anfitrion' => $sala['anfitrion'], 'soy_anfitrion' => $sala['anfitrion'] === $request->user()->id,
            'miembros' => collect($sala['miembros'])->map(fn (int $id): array => ['id' => $id, 'name' => $usuarios[$id]->name ?? 'Alguien', 'avatar_url' => $usuarios[$id]->avatar_url ?? null])->values(),
            // Los dos relojes son del servidor: así no importa cuánto se adelante o atrase el de cada dispositivo.
            'estado' => ['tiempo' => $sala['tiempo'], 'pausado' => $sala['pausado'], 'actualizado' => $sala['actualizado'], 'ahora' => $this->ahoraMs()],
            'mensajes' => collect($sala['mensajes'])->filter(fn (array $m): bool => $m['id'] > $desde)->values(),
        ];
    }

    public function crear(Request $request): JsonResponse
    {
        $datos = $request->validate([
            'clave' => ['required', 'string', 'regex:/^(tmdb|anime)-(pelicula|serie)-[A-Za-z0-9_-]{1,80}$/'],
            'titulo' => ['required', 'string', 'max:255'],
        ]);
        $codigo = Str::lower(Str::random(8));
        $sala = ['anfitrion' => $request->user()->id, 'clave' => $datos['clave'], 'titulo' => trim($datos['titulo']), 'miembros' => [$request->user()->id],
            'tiempo' => 0.0, 'pausado' => true, 'actualizado' => $this->ahoraMs(), 'mensajes' => [], 'siguiente_mensaje' => 1];
        Cache::put($this->clave($codigo), $sala, now()->addHours(self::TTL_HORAS));

        return response()->json($this->vista($codigo, $sala, $request), 201);
    }

    /** Entrar en la sala: solo amigos (seguimiento mutuo) de quien la creó. Repetirlo no hace nada. */
    public function unirse(Request $request, string $codigo): JsonResponse
    {
        $yo = $request->user()->id;

        return response()->json($this->conSala($codigo, function (array &$sala) use ($yo, $request, $codigo): array {
            if (! in_array($yo, $sala['miembros'], true)) {
                abort_unless(Avisos::sonAmigos($yo, $sala['anfitrion']), 403, 'Solo los amigos de quien creó la sala pueden entrar.');
                abort_if(count($sala['miembros']) >= self::MAX_MIEMBROS, 422, 'La sala está llena.');
                $sala['miembros'][] = $yo;
            }

            return $this->vista($codigo, $sala, $request);
        }));
    }

    public function estado(Request $request, string $codigo): JsonResponse
    {
        $desde = max(0, (int) $request->query('desde', 0));
        $sala = Cache::get($this->clave($codigo));
        abort_if($sala === null, 404, 'La sala ya no existe.');
        $this->miembroDe($sala, $request);

        return response()->json($this->vista($codigo, $sala, $request, $desde))->header('Cache-Control', 'no-store');
    }

    /** Solo quien creó la sala marca dónde va el vídeo y si está en pausa; el resto se ajusta a eso. */
    public function marcar(Request $request, string $codigo): JsonResponse
    {
        $datos = $request->validate(['tiempo' => ['required', 'numeric', 'between:0,86400'], 'pausado' => ['required', 'boolean']]);

        return response()->json($this->conSala($codigo, function (array &$sala) use ($datos, $request): array {
            abort_unless($sala['anfitrion'] === $request->user()->id, 403, 'Solo quien creó la sala controla la reproducción.');
            $sala['tiempo'] = round((float) $datos['tiempo'], 2);
            $sala['pausado'] = (bool) $datos['pausado'];
            $sala['actualizado'] = $this->ahoraMs();

            return ['ok' => true];
        }));
    }

    public function mensaje(Request $request, string $codigo): JsonResponse
    {
        $datos = $request->validate(['texto' => ['required', 'string', 'max:300']]);
        $texto = trim($datos['texto']);
        abort_if($texto === '', 422, 'Escribe un mensaje.');

        return response()->json($this->conSala($codigo, function (array &$sala) use ($texto, $request): array {
            $this->miembroDe($sala, $request);
            $sala['mensajes'][] = ['id' => $sala['siguiente_mensaje']++, 'usuario_id' => $request->user()->id, 'nombre' => $request->user()->name, 'texto' => $texto];
            $sala['mensajes'] = array_slice($sala['mensajes'], -self::MAX_MENSAJES);

            return ['ok' => true];
        }), 201);
    }

    /** Avisa a un amigo de que tiene una sala esperándole (solo quien la creó, y solo a amigos). */
    public function invitar(Request $request, string $codigo): JsonResponse
    {
        $datos = $request->validate(['amigo_id' => ['required', 'integer', 'exists:users,id']]);
        $sala = Cache::get($this->clave($codigo));
        abort_if($sala === null, 404, 'La sala ya no existe.');
        abort_unless($sala['anfitrion'] === $request->user()->id, 403, 'Solo quien creó la sala puede invitar.');
        abort_unless(Avisos::sonAmigos($request->user()->id, $datos['amigo_id']), 403, 'Solo puedes invitar a tus amigos.');
        Avisos::salaNueva($request->user()->id, $datos['amigo_id'], $codigo, $sala['titulo']);

        return response()->json(['invitado' => true], 201);
    }

    /** Salir de la sala; si sale quien la creó, la sala se cierra para todos. */
    public function salir(Request $request, string $codigo): JsonResponse
    {
        $this->conSala($codigo, function (?array &$sala) use ($request): null {
            $this->miembroDe($sala, $request);
            if ($sala['anfitrion'] === $request->user()->id) {
                $sala = null;
            } else {
                $sala['miembros'] = array_values(array_diff($sala['miembros'], [$request->user()->id]));
            }

            return null;
        });

        return response()->json(['message' => 'Has salido de la sala.']);
    }
}
