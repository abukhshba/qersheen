<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Services\SubscriptionService;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class SubscriptionController extends Controller
{
    public function show(Request $request, SubscriptionService $subscriptions): JsonResponse
    {
        return ApiResponse::success([
            ...$subscriptions->status($request->user()),
            'pro_features' => ['ملخص مالي أسبوعي ذكي', 'تصنيف تلقائي للمعاملات', 'قراءة الفواتير والإيصالات (قريباً)'],
        ]);
    }
}
