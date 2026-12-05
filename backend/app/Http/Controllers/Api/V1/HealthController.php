<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Redis;
use Throwable;

/** Liveness and dependency check for Docker health checks. Reveals no versions or config. */
class HealthController extends Controller
{
    public function __invoke(): JsonResponse
    {
        $checks = ['database' => $this->probe(fn () => DB::select('SELECT 1')), 'redis' => $this->probe(fn () => Redis::connection()->ping())];
        $ok = ! in_array(false, $checks, true);

        return response()->json(['status' => $ok ? 'ok' : 'degraded', 'checks' => $checks], $ok ? 200 : 503);
    }

    private function probe(callable $fn): bool
    {
        try {
            $fn();

            return true;
        } catch (Throwable) {
            return false;
        }
    }
}
