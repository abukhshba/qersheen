<?php

namespace App\Support;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Pagination\LengthAwarePaginator;

/**
 * Single response envelope for the whole API: { success, message, data } (+ errors / error_code on failure).
 */
final class ApiResponse
{
    public static function success(mixed $data = null, string $message = 'تمت العملية بنجاح', int $status = 200): JsonResponse
    {
        if ($data instanceof JsonResource) {
            $data = $data->resolve(request());
        }

        return response()->json(['success' => true, 'message' => $message, 'data' => $data], $status);
    }

    public static function created(mixed $data = null, string $message = 'تم الحفظ بنجاح'): JsonResponse
    {
        return self::success($data, $message, 201);
    }

    /**
     * @param  class-string<JsonResource>  $resource
     */
    public static function paginated(LengthAwarePaginator $paginator, string $resource, string $message = 'تم جلب البيانات'): JsonResponse
    {
        return self::success([
            'items' => $resource::collection($paginator->getCollection())->resolve(request()),
            'meta' => [
                'current_page' => $paginator->currentPage(),
                'last_page' => $paginator->lastPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
            ],
        ], $message);
    }

    public static function error(string $message, int $status = 400, ?array $errors = null, ?string $code = null): JsonResponse
    {
        return response()->json(array_filter([
            'success' => false,
            'message' => $message,
            'data' => null,
            'error_code' => $code,
            'errors' => $errors,
        ], fn ($v, $k) => $v !== null || $k === 'data', ARRAY_FILTER_USE_BOTH), $status);
    }
}
