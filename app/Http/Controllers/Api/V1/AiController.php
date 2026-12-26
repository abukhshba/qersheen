<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\SuggestCategoryRequest;
use App\Services\Ai\AiService;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class AiController extends Controller
{
    public function __construct(private AiService $ai) {}

    public function weeklySummary(Request $request): JsonResponse
    {
        return ApiResponse::success($this->ai->weeklySummary($request->user(), $request->boolean('refresh')));
    }

    public function suggestCategory(SuggestCategoryRequest $request): JsonResponse
    {
        return ApiResponse::success($this->ai->suggestCategory(
            $request->user(),
            $request->input('text'),
            $request->input('type', 'expense'),
        ));
    }
}
