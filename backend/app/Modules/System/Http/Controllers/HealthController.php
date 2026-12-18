<?php

namespace App\Modules\System\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

/**
 * Health endpoints for load balancers and uptime monitors. They reveal only
 * up/down per dependency - no versions, hosts or error messages.
 */
class HealthController extends Controller
{
    /**
     * Liveness: the PHP process can serve requests.
     *
     * @unauthenticated
     */
    public function live(): JsonResponse
    {
        return response()->json(['success' => true, 'data' => ['status' => 'ok']]);
    }

    /**
     * Readiness: database and cache are reachable.
     *
     * @unauthenticated
     */
    public function ready(): JsonResponse
    {
        $checks = [
            'database' => $this->check(fn () => DB::select('select 1')),
            'cache' => $this->check(function (): void {
                $key = 'health:'.Str::random(8);
                Cache::put($key, 1, 10);
                Cache::forget($key);
            }),
        ];

        $healthy = ! in_array('down', $checks, true);

        return response()->json([
            'success' => $healthy,
            'data' => ['status' => $healthy ? 'ok' : 'degraded', 'checks' => $checks],
        ], $healthy ? 200 : 503);
    }

    private function check(callable $probe): string
    {
        try {
            $probe();

            return 'up';
        } catch (Throwable $exception) {
            report($exception);

            return 'down';
        }
    }
}
