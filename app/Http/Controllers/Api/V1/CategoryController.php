<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\CategoryRequest;
use App\Http\Resources\CategoryResource;
use App\Models\Category;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class CategoryController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $query = Category::visibleTo($request->user())
            ->when($request->query('type'), fn ($q, $t) => $q->where('type', $t))
            ->when($request->query('q'), fn ($q, $s) => $q->where(fn ($q) => $q->where('name_ar', 'like', "%{$s}%")->orWhere('name_en', 'like', "%{$s}%")))
            ->orderByRaw('user_id IS NULL DESC')->orderBy('id');

        return ApiResponse::paginated($query->paginate(min(200, (int) $request->query('per_page', 100))), CategoryResource::class);
    }

    public function store(CategoryRequest $request): JsonResponse
    {
        $category = $request->user()->categories()->create($request->validated());

        return ApiResponse::created(CategoryResource::make($category));
    }

    public function show(Request $request, int $id): JsonResponse
    {
        return ApiResponse::success(CategoryResource::make(Category::visibleTo($request->user())->findOrFail($id)));
    }

    public function update(CategoryRequest $request, int $id): JsonResponse
    {
        $category = $this->ownedOrFail($request, $id);
        $category->update($request->validated());

        return ApiResponse::success(CategoryResource::make($category), 'تم تحديث الفئة');
    }

    public function destroy(Request $request, int $id): JsonResponse
    {
        $this->ownedOrFail($request, $id)->delete(); // transactions keep existing with category_id = NULL

        return ApiResponse::success(null, 'تم حذف الفئة');
    }

    private function ownedOrFail(Request $request, int $id): Category
    {
        $category = Category::visibleTo($request->user())->findOrFail($id);
        abort_if($category->isSystem(), 403, 'لا يمكن تعديل أو حذف الفئات الأساسية.');

        return $category;
    }
}
