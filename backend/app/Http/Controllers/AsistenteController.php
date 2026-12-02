<?php

namespace App\Http\Controllers;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Validator;

/** Asistente de TFlix: reenvía la conversación a NVIDIA NIM. Sin sesión no se atiende; la clave nunca sale del servidor. */
class AsistenteController extends Controller
{
    private const INSTRUCCIONES = 'Eres el asistente de TFlix, una app para descubrir películas y series en español. Responde breve y claro, en el idioma de la persona. Puedes recomendar títulos, explicar cómo usar TFlix y hablar de cine. No inventes estrenos ni datos concretos que no conozcas; si no lo sabes, dilo.';

    public function chat(Request $peticion): JsonResponse
    {
        $validacion = Validator::make($peticion->all(), [
            'mensajes' => ['required', 'array', 'min:1', 'max:12'],
            'mensajes.*.rol' => ['required', 'in:user,assistant'],
            'mensajes.*.texto' => ['required', 'string', 'min:1', 'max:1000'],
        ]);
        if ($validacion->fails()) {
            return response()->json(['message' => 'Escribe un mensaje de hasta 1000 caracteres.'], 422);
        }

        $clave = config('services.nim.key');
        if (! is_string($clave) || trim($clave) === '') {
            return response()->json(['message' => 'El asistente no está configurado en este servidor.'], 503);
        }

        $mensajes = [['role' => 'system', 'content' => self::INSTRUCCIONES]];
        foreach ($peticion->input('mensajes') as $mensaje) {
            $mensajes[] = ['role' => $mensaje['rol'], 'content' => $mensaje['texto']];
        }

        try {
            $respuesta = Http::withToken($clave)->acceptJson()->withoutRedirecting()->connectTimeout(5)->timeout(30)
                ->post(rtrim((string) config('services.nim.url'), '/').'/chat/completions', [
                    'model' => (string) config('services.nim.modelo'),
                    'messages' => $mensajes,
                    'max_tokens' => 512,
                    'temperature' => 0.5,
                ]);
        } catch (ConnectionException) {
            return response()->json(['message' => 'El asistente no responde ahora mismo. Prueba de nuevo en un rato.'], 502);
        }

        $texto = $respuesta->successful() ? $respuesta->json('choices.0.message.content') : null;
        if (! is_string($texto) || trim($texto) === '') {
            return response()->json(['message' => 'El asistente no responde ahora mismo. Prueba de nuevo en un rato.'], 502);
        }

        return response()->json(['respuesta' => trim($texto)]);
    }
}
