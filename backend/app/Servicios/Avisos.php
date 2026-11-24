<?php

namespace App\Servicios;

use Illuminate\Support\Facades\DB;

/** Crea los avisos de la app. Cada usuario conserva como mucho los últimos MAXIMO. */
class Avisos
{
    public const MAXIMO = 200;

    public static function nuevoSeguidor(int $seguidorId, int $seguidoId): void
    {
        self::crear($seguidoId, $seguidorId, 'seguidor', '', null);
    }

    /** Avisa a los amigos (seguimiento mutuo) de quien reseña un título por primera vez. */
    public static function resenaNueva(int $autorId, string $clave, ?string $titulo): void
    {
        $amigos = DB::table('seguimientos as a')
            ->join('seguimientos as b', fn ($union) => $union->on('a.seguido_id', '=', 'b.seguidor_id')->on('a.seguidor_id', '=', 'b.seguido_id'))
            ->where('a.seguidor_id', $autorId)->pluck('a.seguido_id');
        foreach ($amigos as $amigoId) {
            self::crear((int) $amigoId, $autorId, 'resena', $clave, $titulo);
        }
    }

    /** Recomendación de un título a un amigo: si ya se la habías hecho, vuelve a aparecer como nueva. */
    public static function recomendacion(int $autorId, int $amigoId, string $clave, string $titulo): void
    {
        DB::table('notificaciones')->where('user_id', $amigoId)->where('actor_id', $autorId)->where('tipo', 'recomendacion')->where('clave', $clave)->delete();
        self::crear($amigoId, $autorId, 'recomendacion', $clave, $titulo);
    }

    /** Una sala esperando al amigo: el aviso lleva a la ficha con el código de la sala. */
    public static function salaNueva(int $anfitrionId, int $amigoId, string $codigo, string $titulo): void
    {
        DB::table('notificaciones')->where('user_id', $amigoId)->where('actor_id', $anfitrionId)->where('tipo', 'sala')->where('clave', $codigo)->delete();
        self::crear($amigoId, $anfitrionId, 'sala', $codigo, $titulo);
    }

    /** ¿Se siguen mutuamente? (así se define ser amigos) */
    public static function sonAmigos(int $unoId, int $otroId): bool
    {
        return DB::table('seguimientos')->where('seguidor_id', $unoId)->where('seguido_id', $otroId)->exists()
            && DB::table('seguimientos')->where('seguidor_id', $otroId)->where('seguido_id', $unoId)->exists();
    }

    /** Invitación a colaborar en una lista: si ya hubo una (rechazada o retirada) vuelve a avisar. */
    public static function invitacionALista(int $propietarioId, int $invitadoId, int $listaId, string $nombre): void
    {
        self::retirarInvitacion($invitadoId, $listaId);
        self::crear($invitadoId, $propietarioId, 'invitacion', (string) $listaId, $nombre);
    }

    public static function retirarInvitacion(int $invitadoId, int $listaId): void
    {
        DB::table('notificaciones')->where('user_id', $invitadoId)->where('tipo', 'invitacion')->where('clave', (string) $listaId)->delete();
    }

    private static function crear(int $destinatarioId, int $actorId, string $tipo, string $clave, ?string $titulo): void
    {
        if ($destinatarioId === $actorId) {
            return;
        }
        $creado = DB::table('notificaciones')->insertOrIgnore([
            'user_id' => $destinatarioId, 'actor_id' => $actorId, 'tipo' => $tipo, 'clave' => $clave,
            'titulo' => $titulo, 'created_at' => now(), 'updated_at' => now(),
        ]);
        if ($creado) {
            $conservar = DB::table('notificaciones')->where('user_id', $destinatarioId)->orderByDesc('id')->limit(self::MAXIMO)->pluck('id');
            if ($conservar->count() === self::MAXIMO) {
                DB::table('notificaciones')->where('user_id', $destinatarioId)->where('id', '<', $conservar->last())->delete();
            }
        }
    }
}
