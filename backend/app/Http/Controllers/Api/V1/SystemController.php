<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Services\Monitoring\SystemMonitor;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;

/** System health for the Settings page (signed-in administrator only). */
class SystemController extends Controller
{
    public function __construct(private readonly SystemMonitor $monitor) {}

    public function status(): JsonResponse
    {
        $last = $this->monitor->last();

        return ApiResponse::ok([
            'checked_at' => $last['checked_at'] ?? null,
            'checks' => $last['checks'] ?? [],
            'alerts' => ['email' => (bool) config('monitoring.alert_email'), 'webhook' => (bool) config('monitoring.alert_webhook_url')],
        ]);
    }

    public function check(): JsonResponse
    {
        $checks = $this->monitor->run();

        return ApiResponse::ok(['checked_at' => now()->toIso8601String(), 'checks' => $checks, 'alerts' => ['email' => (bool) config('monitoring.alert_email'), 'webhook' => (bool) config('monitoring.alert_webhook_url')]]);
    }
}
