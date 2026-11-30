<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Servicios\Avisos;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rules\File;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Perfiles públicos, edición del propio perfil (foto, banner y estado), seguimientos (mutuo = amigos) y listas de títulos.
 */
class PerfilesController extends Controller
{
    private const CLAVE = '/^(tmdb|anime)-(pelicula|serie)-[A-Za-z0-9_-]{1,80}$/';

    private const POSTER = '/^(\/[A-Za-z0-9_-]+\.(jpg|jpeg|png|webp)|https:\/\/media\.kitsu\.(io|app)\/[A-Za-z0-9_.\/-]+)$/i';

    private const MAX_LISTAS = 50;

    private const MAX_ELEMENTOS = 500;

    public function buscar(Request $request): JsonResponse
    {
        $consulta = trim((string) $request->query('q', ''));
        if (mb_strlen($consulta) < 2) {
            return response()->json(['usuarios' => []]);
        }
        $usuarios = User::query()->where('name', 'like', '%'.addcslashes($consulta, '%_\\').'%')->orderBy('name')->limit(20)->get();

        return response()->json(['usuarios' => $usuarios->map(fn (User $usuario): array => $this->resumen($usuario))]);
    }

    /** Directorio de todas las cuentas (solo con sesión): paginado, con búsqueda opcional por nombre y si la persona sigue a cada una. */
    public function directorio(Request $request): JsonResponse
    {
        $consulta = trim((string) $request->query('q', ''));
        $consulta = mb_substr($consulta, 0, 60);
        $pagina = User::query()
            ->when($consulta !== '', fn ($q) => $q->where('name', 'like', '%'.addcslashes($consulta, '%_\\').'%'))
            ->orderBy('name')->orderBy('id')
            ->paginate(24, ['*'], 'pagina');
        $siguiendo = DB::table('seguimientos')->where('seguidor_id', $request->user()->id)
            ->whereIn('seguido_id', $pagina->pluck('id'))->pluck('seguido_id')->all();

        return response()->json([
            'usuarios' => $pagina->getCollection()->map(fn (User $usuario): array => [
                ...$this->resumen($usuario),
                'es_yo' => $usuario->id === $request->user()->id,
                'siguiendo' => in_array($usuario->id, $siguiendo, true),
            ])->values(),
            'total' => $pagina->total(),
            'pagina' => $pagina->currentPage(),
            'paginas' => $pagina->lastPage(),
        ]);
    }

    public function perfil(Request $request, int $id): JsonResponse
    {
        $usuario = User::query()->findOrFail($id);
        $seguidores = $this->usuarios(DB::table('seguimientos')->where('seguido_id', $id)->pluck('seguidor_id'));
        $siguiendo = $this->usuarios(DB::table('seguimientos')->where('seguidor_id', $id)->pluck('seguido_id'));
        $idsSeguidores = $seguidores->pluck('id');
        $visitante = $request->user();

        return response()->json(['perfil' => [
            ...$this->resumen($usuario),
            'banner_url' => $usuario->banner_url,
            'banner_alto' => $usuario->banner_alto,
            'rol' => $usuario->rolEfectivo(),
            'miembro_desde' => $usuario->created_at?->toDateString(),
            'seguidores' => $seguidores->values(),
            'siguiendo' => $siguiendo->values(),
            'amigos' => $siguiendo->whereIn('id', $idsSeguidores)->values(),
            'listas' => $this->listasDe($id, $visitante?->id),
            'resenas' => DB::table('resenas')->where('user_id', $id)->orderByDesc('updated_at')->limit(50)
                ->get(['id', 'pelicula_id', 'pelicula_titulo', 'pelicula_poster', 'spoiler', 'titulo', 'puntuacion', 'texto', 'updated_at'])
                ->map(fn (object $r): object => (object) [...(array) $r, 'spoiler' => (bool) $r->spoiler]),
            'relacion' => [
                'propio' => $visitante?->id === $id,
                'lo_sigo' => $visitante !== null && $idsSeguidores->contains($visitante->id),
                'me_sigue' => $visitante !== null && $siguiendo->contains('id', $visitante->id),
            ],
        ]]);
    }

    public function actualizar(Request $request): JsonResponse
    {
        $datos = $request->validate([
            'name' => ['sometimes', 'required', 'string', 'max:255'],
            'estado' => ['sometimes', 'nullable', 'string', 'max:140'],
            'avatar' => ['sometimes', File::image()->types(['jpeg', 'png', 'webp', 'gif'])->max(5 * 1024), $this->imagenReal(...)],
            'banner' => ['sometimes', File::image()->types(['jpeg', 'png', 'webp', 'gif'])->max(10 * 1024), $this->imagenReal(...)],
            'quitar_avatar' => ['sometimes', 'boolean'],
            'quitar_banner' => ['sometimes', 'boolean'],
            'banner_alto' => ['sometimes', 'nullable', 'integer', 'between:20,60'],
        ]);
        $usuario = $request->user();
        foreach (['avatar', 'banner'] as $campo) {
            $nueva = $request->file($campo);
            if ($nueva || $request->boolean("quitar_$campo")) {
                if ($usuario->{$campo}) {
                    Storage::disk('local')->delete($usuario->{$campo});
                }
                $usuario->{$campo} = $nueva?->store('perfiles', 'local');
            }
        }
        if (array_key_exists('name', $datos)) {
            $usuario->name = $datos['name'];
        }
        if (array_key_exists('banner_alto', $datos)) {
            $usuario->banner_alto = $datos['banner_alto'];
        }
        if (array_key_exists('estado', $datos)) {
            $usuario->estado = filled($datos['estado']) ? trim($datos['estado']) : null;
        }
        $usuario->save();

        return response()->json(['usuario' => $usuario->fresh()]);
    }

    /**
     * Comprueba el contenido, no el nombre: solo JPEG, PNG, WebP o GIF que se puedan leer como imagen.
     */
    private function imagenReal(string $atributo, mixed $archivo, \Closure $fallo): void
    {
        $info = $archivo instanceof UploadedFile ? @getimagesize($archivo->getRealPath()) : false;
        if (! $info || ! in_array($info[2], [IMAGETYPE_JPEG, IMAGETYPE_PNG, IMAGETYPE_WEBP, IMAGETYPE_GIF], true)) {
            $fallo('El archivo no es una imagen JPEG, PNG, WebP o GIF válida.');
        }
    }

    public function imagen(string $archivo): StreamedResponse
    {
        $ruta = "perfiles/$archivo";
        abort_unless(Storage::disk('local')->exists($ruta), 404);

        return Storage::disk('local')->response($ruta, null, [
            'Cache-Control' => 'public, max-age=31536000, immutable',
            'X-Content-Type-Options' => 'nosniff',
            'Content-Security-Policy' => "default-src 'none'",
        ]);
    }

    public function seguir(Request $request, int $id): JsonResponse
    {
        User::query()->findOrFail($id);
        abort_if($request->user()->id === $id, 422, 'No puedes seguirte a ti mismo.');
        $nuevo = DB::table('seguimientos')->insertOrIgnore(['seguidor_id' => $request->user()->id, 'seguido_id' => $id, 'created_at' => now(), 'updated_at' => now()]);
        if ($nuevo) {
            Avisos::nuevoSeguidor($request->user()->id, $id);
        }

        return response()->json(['siguiendo' => true]);
    }

    public function dejarDeSeguir(Request $request, int $id): JsonResponse
    {
        DB::table('seguimientos')->where('seguidor_id', $request->user()->id)->where('seguido_id', $id)->delete();

        return response()->json(['siguiendo' => false]);
    }

    public function listas(Request $request): JsonResponse
    {
        return response()->json(['listas' => $this->listasDe($request->user()->id, $request->user()->id)]);
    }

    public function crearLista(Request $request): JsonResponse
    {
        $datos = $request->validate(['nombre' => ['required', 'string', 'max:80'], 'descripcion' => ['nullable', 'string', 'max:500']]);
        $usuarioId = $request->user()->id;
        abort_if(DB::table('listas')->where('user_id', $usuarioId)->count() >= self::MAX_LISTAS, 422, 'Has llegado al máximo de listas.');
        $id = DB::table('listas')->insertGetId(['user_id' => $usuarioId, 'nombre' => trim($datos['nombre']), 'descripcion' => $datos['descripcion'] ?? null, 'created_at' => now(), 'updated_at' => now()]);

        return response()->json(['lista' => $this->listasDe($usuarioId, $usuarioId)->firstWhere('id', $id)], 201);
    }

    public function actualizarLista(Request $request, int $lista): JsonResponse
    {
        $fila = $this->propia($request, $lista);
        abort_if($fila->principal, 422, '«Mi lista» no se puede renombrar.');
        $datos = $request->validate(['nombre' => ['required', 'string', 'max:80'], 'descripcion' => ['nullable', 'string', 'max:500']]);
        DB::table('listas')->where('id', $lista)->update(['nombre' => trim($datos['nombre']), 'descripcion' => $datos['descripcion'] ?? null, 'updated_at' => now()]);

        return response()->json(['lista' => $this->listasDe($request->user()->id, $request->user()->id)->firstWhere('id', $lista)]);
    }

    public function borrarLista(Request $request, int $lista): JsonResponse
    {
        abort_if($this->propia($request, $lista)->principal, 422, '«Mi lista» no se puede borrar.');
        DB::table('listas')->where('id', $lista)->delete();

        return response()->json(['message' => 'Lista borrada.']);
    }

    public function anadirElemento(Request $request, int $lista): JsonResponse
    {
        $this->editable($request, $lista);
        $datos = $request->validate($this->reglasElemento(''));
        $existe = DB::table('lista_elementos')->where('lista_id', $lista)->where('clave', $datos['clave'])->exists();
        abort_if(! $existe && DB::table('lista_elementos')->where('lista_id', $lista)->count() >= self::MAX_ELEMENTOS, 422, 'La lista está llena.');
        $this->guardarElementos($lista, [$datos]);

        return response()->json(['lista' => $this->listasDe($request->user()->id, $request->user()->id)->firstWhere('id', $lista)]);
    }

    public function quitarElemento(Request $request, int $lista, string $clave): JsonResponse
    {
        $this->editable($request, $lista);
        DB::table('lista_elementos')->where('lista_id', $lista)->where('clave', $clave)->delete();

        return response()->json(['lista' => $this->listasDe($request->user()->id, $request->user()->id)->firstWhere('id', $lista)]);
    }

    /**
     * Copia a «Mi lista» lo que el usuario tenía guardado solo en el navegador.
     */
    public function importarPrincipal(Request $request): JsonResponse
    {
        $datos = $request->validate(['elementos' => ['present', 'array', 'max:200'], ...$this->reglasElemento('elementos.*.')]);
        $principal = $this->principal($request->user()->id);
        $libres = self::MAX_ELEMENTOS - DB::table('lista_elementos')->where('lista_id', $principal)->count();
        $this->guardarElementos($principal, array_slice($datos['elementos'], 0, max(0, $libres)));

        return response()->json(['listas' => $this->listasDe($request->user()->id, $request->user()->id)]);
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    private function reglasElemento(string $prefijo): array
    {
        return [
            "{$prefijo}clave" => ['required', 'string', 'regex:'.self::CLAVE],
            "{$prefijo}titulo" => ['required', 'string', 'max:255'],
            "{$prefijo}poster" => ['nullable', 'string', 'max:255', 'regex:'.self::POSTER],
            "{$prefijo}fecha_estreno" => ['nullable', 'string', 'regex:/^\d{4}(-\d{2}(-\d{2})?)?$/'],
        ];
    }

    /**
     * @param  array<int, array{clave: string, titulo: string, poster?: ?string, fecha_estreno?: ?string}>  $elementos
     */
    private function guardarElementos(int $lista, array $elementos): void
    {
        if (! $elementos) {
            return;
        }
        DB::table('lista_elementos')->upsert(array_map(fn (array $elemento): array => [
            'lista_id' => $lista, 'clave' => $elemento['clave'], 'titulo' => $elemento['titulo'],
            'poster' => $elemento['poster'] ?? null, 'fecha_estreno' => $elemento['fecha_estreno'] ?? null,
            'created_at' => now(), 'updated_at' => now(),
        ], $elementos), ['lista_id', 'clave'], ['titulo', 'poster', 'fecha_estreno', 'updated_at']);
        DB::table('listas')->where('id', $lista)->update(['updated_at' => now()]);
    }

    /** Fila de la lista y rol de quien pregunta: «propietario», «colaborador» (invitación aceptada) o 404 si no tiene relación. */
    private function rolEn(Request $request, int $lista): array
    {
        $fila = DB::table('listas')->where('id', $lista)->first();
        abort_unless($fila, 404);
        if ($fila->user_id === $request->user()->id) {
            return [$fila, 'propietario'];
        }
        $colabora = DB::table('lista_colaboradores')->where('lista_id', $lista)->where('user_id', $request->user()->id)->where('estado', 'aceptada')->exists();
        abort_unless($colabora, 404);

        return [$fila, 'colaborador'];
    }

    /** Solo quien creó la lista (cambiar nombre, borrarla, gestionar miembros). */
    private function propia(Request $request, int $lista): object
    {
        [$fila, $rol] = $this->rolEn($request, $lista);
        abort_unless($rol === 'propietario', 403, 'Solo quien creó la lista puede hacer esto.');

        return $fila;
    }

    /** Quien puede añadir y quitar títulos: la persona propietaria y sus colaboradores. */
    private function editable(Request $request, int $lista): object
    {
        return $this->rolEn($request, $lista)[0];
    }

    private function principal(int $usuarioId): int
    {
        $id = DB::table('listas')->where('user_id', $usuarioId)->where('principal', true)->value('id');

        return $id ?? DB::table('listas')->insertGetId(['user_id' => $usuarioId, 'nombre' => 'Mi lista', 'principal' => true, 'created_at' => now(), 'updated_at' => now()]);
    }

    /**
     * Listas de un usuario («Mi lista» primero) con sus títulos en el formato que usa el catálogo.
     *
     * @return Collection<int, array<string, mixed>>
     */
    private function listasDe(int $usuarioId, ?int $visitanteId = null): Collection
    {
        $this->principal($usuarioId);
        $propias = DB::table('listas')->where('user_id', $usuarioId)->orderByDesc('principal')->orderBy('id')->get();
        $compartidas = DB::table('listas')->join('lista_colaboradores as c', 'c.lista_id', '=', 'listas.id')
            ->where('c.user_id', $usuarioId)->where('c.estado', 'aceptada')->orderBy('listas.id')->get('listas.*');
        $listas = $propias->concat($compartidas);
        $elementos = DB::table('lista_elementos')->whereIn('lista_id', $listas->pluck('id'))->orderByDesc('id')->get()->groupBy('lista_id');
        $miembros = DB::table('lista_colaboradores')->whereIn('lista_id', $listas->pluck('id'))->orderBy('id')->get()->groupBy('lista_id');
        $usuarios = User::query()->whereIn('id', $listas->pluck('user_id')->merge($miembros->flatten()->pluck('user_id'))->unique())->get()->keyBy('id');

        return $listas->map(function (object $lista) use ($elementos, $miembros, $usuarios, $usuarioId, $visitanteId): array {
            $gestiona = $visitanteId !== null && $visitanteId === $lista->user_id;
            $de = fn (object $fila): array => [...$this->resumen($usuarios[$fila->user_id]), 'estado' => $fila->estado];

            return [
                'id' => $lista->id, 'nombre' => $lista->nombre, 'descripcion' => $lista->descripcion, 'principal' => (bool) $lista->principal,
                'rol' => $lista->user_id === $usuarioId ? 'propietario' : 'colaborador',
                'propietario' => $this->resumen($usuarios[$lista->user_id]),
                // Las invitaciones sin aceptar solo las ve quien creó la lista.
                'colaboradores' => ($miembros[$lista->id] ?? collect())->filter(fn (object $fila): bool => $fila->estado === 'aceptada' || $gestiona)->map($de)->values(),
                'elementos' => ($elementos[$lista->id] ?? collect())->map(function (object $elemento): array {
                    [$catalogo, $tipo, $id] = explode('-', $elemento->clave, 3);

                    return ['clave' => $elemento->clave, 'catalogo' => $catalogo, 'tipo' => $tipo, 'id' => $id,
                        'titulo' => $elemento->titulo, 'poster' => $elemento->poster, 'fecha_estreno' => $elemento->fecha_estreno];
                })->values(),
            ];
        });
    }

    /**
     * @param  Collection<int, int>  $ids
     * @return Collection<int, array<string, mixed>>
     */
    private function usuarios(Collection $ids): Collection
    {
        return User::query()->whereIn('id', $ids)->orderBy('name')->get()->map(fn (User $usuario): array => $this->resumen($usuario));
    }

    /**
     * Lo público de un usuario: nunca el correo.
     *
     * @return array{id: int, name: string, estado: ?string, avatar_url: ?string}
     */
    private function resumen(User $usuario): array
    {
        return ['id' => $usuario->id, 'name' => $usuario->name, 'estado' => $usuario->estado, 'avatar_url' => $usuario->avatar_url];
    }
}
