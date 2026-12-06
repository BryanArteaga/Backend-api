<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

/**
 * Propaga un identificador de correlación por solicitud y respuesta.
 *
 * Si el cliente envía X-Correlation-ID se reutiliza; si no, se genera uno.
 * El identificador queda disponible en los atributos de la petición y en el
 * contexto compartido del log, y se devuelve en la cabecera de la respuesta.
 */
class CorrelationId
{
    public function handle(Request $request, Closure $next): Response
    {
        $correlationId = trim((string) $request->header('X-Correlation-ID'));
        $correlationId = str_replace(["\r", "\n"], '', $correlationId);

        if ($correlationId === '') {
            $correlationId = (string) Str::uuid();
        }

        $correlationId = substr($correlationId, 0, 128);

        $request->attributes->set('correlation_id', $correlationId);
        Log::withContext(['correlation_id' => $correlationId]);

        $response = $next($request);
        $response->headers->set('X-Correlation-ID', $correlationId);

        return $response;
    }
}
