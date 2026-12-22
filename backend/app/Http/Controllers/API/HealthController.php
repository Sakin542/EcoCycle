<?php

namespace App\Http\Controllers\API;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/** Liveness + database check for monitors, Docker health checks and load balancers. */
class HealthController extends Controller
{
    public function index(): JsonResponse
    {
        try {
            DB::select('SELECT 1');
            $database = 'connected';
        } catch (Throwable $e) {
            // Log the cause for operators; never return connection details to the client.
            Log::error('Health check: database unreachable', ['exception' => $e::class]);
            $database = 'disconnected';
        }

        $ok = $database === 'connected';

        return response()->json([
            'success' => $ok,
            'message' => $ok ? 'EcoCycle API is running' : 'EcoCycle API is running, but the database is unreachable',
            'database' => $database,
            'version' => config('ecocycle.api_version'),
            'timestamp' => now()->toIso8601String(),
        ], $ok ? 200 : 503);
    }
}
