<?php

namespace App\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

/** Minuto de la película en el que suena cada pista de una banda sonora: lo propone una persona y el resto lo confirma o lo rechaza. */
class BsoMinutosController extends Controller
{
    private const OBRA = '/\Atmdb-(pelicula|serie)-\d{1,12}\z/';

    /** Propuestas de un álbum agrupadas por pista, de más a menos puntos (la propuesta cuenta +1, más los votos). Pública. */
    public function indice(Request $peticion): JsonResponse
    {
        $validacion = Validator::make($peticion->query(), ['obra' => ['required', 'regex:'.self::OBRA], 'album' => ['required', 'integer', 'min:1']]);
        if ($validacion->fails()) {
            return response()->json(['message' => 'Obra o álbum no válidos.'], 422);
        }
        $yo = $peticion->user()?->id;

        $filas = DB::table('bso_minutos')->join('users', 'users.id', '=', 'bso_minutos.user_id')
            ->leftJoin('bso_minuto_votos as v', 'v.minuto_id', '=', 'bso_minutos.id')
            ->where('bso_minutos.obra', $peticion->query('obra'))->where('bso_minutos.album_id', (int) $peticion->query('album'))
            ->groupBy('bso_minutos.id', 'bso_minutos.user_id', 'bso_minutos.pista', 'bso_minutos.segundos', 'users.name')
            ->get(['bso_minutos.id', 'bso_minutos.user_id', 'bso_minutos.pista', 'bso_minutos.segundos', 'users.name as autor', DB::raw('1 + coalesce(sum(v.valor), 0) as puntos')]);

        $votos = $yo === null ? collect() : DB::table('bso_minuto_votos')->where('user_id', $yo)->whereIn('minuto_id', $filas->pluck('id'))->pluck('valor', 'minuto_id');

        $porPista = [];
        foreach ($filas->sortByDesc('puntos') as $fila) {
            $porPista[$fila->pista][] = [
                'id' => $fila->id, 'segundos' => $fila->segundos, 'puntos' => (int) $fila->puntos, 'autor' => $fila->autor,
                'es_mio' => $yo !== null && $fila->user_id === $yo, 'mi_voto' => (int) ($votos[$fila->id] ?? 0),
            ];
        }
        foreach ($porPista as $pista => $lista) {
            $porPista[$pista] = array_slice($lista, 0, 3);
        }

        return response()->json(['minutos' => $porPista]);
    }

    /** Propone el minuto de una pista; si la persona ya había propuesto otro para esa pista, lo corrige y se reinician sus votos. */
    public function proponer(Request $peticion): JsonResponse
    {
        $validacion = Validator::make($peticion->all(), [
            'obra' => ['required', 'regex:'.self::OBRA], 'album' => ['required', 'integer', 'min:1'],
            'pista' => ['required', 'string', 'min:1', 'max:150'], 'segundos' => ['required', 'integer', 'min:0', 'max:21600'],
        ]);
        if ($validacion->fails()) {
            return response()->json(['message' => 'Indica un minuto entre 0:00 y 6:00:00.'], 422);
        }
        $clave = ['user_id' => $peticion->user()->id, 'obra' => $peticion->input('obra'), 'album_id' => (int) $peticion->input('album'), 'pista' => trim($peticion->input('pista'))];
        $existente = DB::table('bso_minutos')->where($clave)->first();
        if ($existente !== null && $existente->segundos === (int) $peticion->input('segundos')) {
            return response()->json(['id' => $existente->id]);
        }
        if ($existente !== null) {
            DB::table('bso_minutos')->where('id', $existente->id)->update(['segundos' => (int) $peticion->input('segundos'), 'updated_at' => now()]);
            DB::table('bso_minuto_votos')->where('minuto_id', $existente->id)->delete();

            return response()->json(['id' => $existente->id]);
        }
        $id = DB::table('bso_minutos')->insertGetId($clave + ['segundos' => (int) $peticion->input('segundos'), 'created_at' => now(), 'updated_at' => now()]);

        return response()->json(['id' => $id], 201);
    }

    /** Confirma (+1) o rechaza (-1) la propuesta de otra persona. No se puede votar la propia. */
    public function votar(Request $peticion, int $id): JsonResponse
    {
        $validacion = Validator::make($peticion->all(), ['valor' => ['required', 'in:1,-1']]);
        if ($validacion->fails()) {
            return response()->json(['message' => 'Voto no válido.'], 422);
        }
        $minuto = DB::table('bso_minutos')->find($id);
        if ($minuto === null) {
            return response()->json(['message' => 'Propuesta no encontrada.'], 404);
        }
        if ($minuto->user_id === $peticion->user()->id) {
            return response()->json(['message' => 'No puedes votar tu propia propuesta.'], 403);
        }
        DB::table('bso_minuto_votos')->updateOrInsert(
            ['minuto_id' => $id, 'user_id' => $peticion->user()->id],
            ['valor' => (int) $peticion->input('valor'), 'updated_at' => now(), 'created_at' => now()],
        );

        return response()->json(['ok' => true]);
    }

    public function quitarVoto(Request $peticion, int $id): JsonResponse
    {
        DB::table('bso_minuto_votos')->where(['minuto_id' => $id, 'user_id' => $peticion->user()->id])->delete();

        return response()->json(['ok' => true]);
    }

    /** La borra su autor o un administrador. */
    public function borrar(Request $peticion, int $id): JsonResponse
    {
        $minuto = DB::table('bso_minutos')->find($id);
        if ($minuto === null) {
            return response()->json(['message' => 'Propuesta no encontrada.'], 404);
        }
        if ($minuto->user_id !== $peticion->user()->id && ! $peticion->user()->esAdmin()) {
            return response()->json(['message' => 'Solo su autor o un administrador pueden borrarla.'], 403);
        }
        DB::table('bso_minutos')->where('id', $id)->delete();

        return response()->json(['ok' => true]);
    }
}
