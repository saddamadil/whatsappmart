<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Services\Analytics\DashboardStats;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class DashboardController extends Controller
{
    public function __construct(private readonly DashboardStats $stats) {}

    public function stats(Request $request): JsonResponse
    {
        $validated = $request->validate(['days' => ['sometimes', 'integer', 'in:1,7,30,90']]);

        return ApiResponse::ok($this->stats->summary((int) ($validated['days'] ?? 30)));
    }

    public function usage(): JsonResponse
    {
        return ApiResponse::ok($this->stats->capacity());
    }
}
