<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Services\DashboardService;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class DashboardController extends Controller
{
    public function summary(Request $request, DashboardService $dashboard): JsonResponse
    {
        $request->validate(['month' => ['nullable', 'date_format:Y-m']]);

        return ApiResponse::success($dashboard->summary($request->user(), $request->query('month')));
    }

    public function expenses(Request $request, DashboardService $dashboard): JsonResponse
    {
        $request->validate(['range' => ['nullable', 'in:'.implode(',', array_keys(DashboardService::EXPENSE_RANGES))]]);

        return ApiResponse::success($dashboard->expenses($request->user(), $request->query('range', '7d')));
    }
}
