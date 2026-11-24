<?php

namespace App\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Throwable;

/** Espacio que ocupa el motor de streaming y limpieza de sus restos. Solo para administradores (TFLIX_ADMIN_EMAILS). */
class AlmacenamientoController extends Controller
{
    private const MOTOR = 'http://127.0.0.1:43127';

    private function motor()
    {
        return Http::withToken(config('services.streaming.secret'))->withoutRedirecting()
            ->connectTimeout(5)->timeout(20)->withOptions(['proxy' => '']);
    }

    private function autorizado(Request $peticion): bool
    {
        return $peticion->user()?->puedeAdministrarAlmacenamiento() === true
            && is_string(config('services.streaming.secret')) && config('services.streaming.secret') !== '';
    }

    private function entero(mixed $valor): ?int
    {
        return is_int($valor) && $valor >= 0 ? $valor : null;
    }

    /** @return array<string, int>|null */
    private function grupo(mixed $datos): ?array
    {
        $carpetas = is_array($datos) ? $this->entero($datos['carpetas'] ?? null) : null;
        $bytes = is_array($datos) ? $this->entero($datos['bytes'] ?? null) : null;

        return $carpetas === null || $bytes === null ? null : ['carpetas' => $carpetas, 'bytes' => $bytes];
    }

    private function error(int $codigo, string $mensaje): JsonResponse
    {
        return response()->json(['error' => $mensaje], $codigo)->header('Cache-Control', 'no-store');
    }

    public function mostrar(Request $peticion): JsonResponse
    {
        if (! $this->autorizado($peticion)) {
            return $this->error(403, 'No tienes permiso para ver el almacenamiento.');
        }
        try {
            $respuesta = $this->motor()->get(self::MOTOR.'/almacenamiento');
            $activas = $this->grupo($respuesta->json('activas'));
            $inactivas = $this->grupo($respuesta->json('inactivas'));
            $eliminables = $this->grupo($respuesta->json('eliminables'));
            $minimo = $this->entero($respuesta->json('minimo_segundos'));
            if (! $respuesta->successful() || in_array(null, [$activas, $inactivas, $eliminables, $minimo], true)) {
                return $this->error(502, 'El motor de streaming no respondió como se esperaba.');
            }

            return response()->json(['activas' => $activas, 'inactivas' => $inactivas, 'eliminables' => $eliminables, 'minimo_segundos' => $minimo])->header('Cache-Control', 'no-store');
        } catch (Throwable $error) {
            return $this->error(503, 'El motor de streaming no está disponible.');
        }
    }

    public function limpiar(Request $peticion): JsonResponse
    {
        if (! $this->autorizado($peticion)) {
            return $this->error(403, 'No tienes permiso para limpiar el almacenamiento.');
        }
        try {
            $respuesta = $this->motor()->post(self::MOTOR.'/almacenamiento/limpiar');
            $borradas = $this->entero($respuesta->json('borradas'));
            $bytes = $this->entero($respuesta->json('bytes'));
            if (! $respuesta->successful() || $borradas === null || $bytes === null) {
                return $this->error(502, 'El motor de streaming no respondió como se esperaba.');
            }

            return response()->json(['borradas' => $borradas, 'bytes' => $bytes])->header('Cache-Control', 'no-store');
        } catch (Throwable $error) {
            return $this->error(503, 'El motor de streaming no está disponible.');
        }
    }
}
