<?php

namespace App\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Sondas de disponibilidad de la práctica 4.4.
 *
 * /api/health comprueba solo que el proceso HTTP responda.
 * /api/ready comprueba la dependencia PostgreSQL con SELECT 1.
 */
class ProbeController extends Controller
{
    public function health(Request $request): JsonResponse
    {
        $correlationId = $this->correlationId($request);

        $payload = ['status' => 'ok'];
        $instanceId = config('app.instance_id');
        if (is_string($instanceId) && $instanceId !== '') {
            // El campo solo aparece cuando INSTANCE_ID está definido, de modo
            // que la forma base de la práctica 4.1 sigue siendo {"status":"ok"}.
            $payload['instance_id'] = $instanceId;
        }

        $this->logOperation($correlationId, '/api/health', 200, 'ok');

        return response()->json($payload, 200);
    }

    public function ready(Request $request): JsonResponse
    {
        $correlationId = $this->correlationId($request);

        try {
            DB::select('SELECT 1');
        } catch (Throwable $exception) {
            // Nunca se registra el mensaje completo ni datos de conexión.
            $this->logOperation(
                $correlationId,
                '/api/ready',
                503,
                'not_ready',
                $exception::class,
            );

            return response()->json(['ready' => false], 503);
        }

        $this->logOperation($correlationId, '/api/ready', 200, 'ready');

        return response()->json(['ready' => true], 200);
    }

    private function correlationId(Request $request): string
    {
        return (string) $request->attributes->get('correlation_id');
    }

    private function logOperation(
        string $correlationId,
        string $route,
        int $httpStatus,
        string $result,
        ?string $exceptionClass = null,
    ): void {
        $context = [
            'correlation_id' => $correlationId,
            'timestamp' => now()->toIso8601String(),
            'route' => $route,
            'result' => $result,
            'http_status' => $httpStatus,
            'instance_id' => config('app.instance_id') ?: 'sin-instancia',
        ];

        if ($exceptionClass !== null) {
            $context['exception_class'] = $exceptionClass;
        }

        if ($httpStatus >= 500) {
            Log::error('probe', $context);

            return;
        }

        Log::info('probe', $context);
    }
}
