<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\BudgetRequest;
use App\Http\Resources\BudgetResource;
use App\Models\Budget;
use App\Services\BudgetService;
use App\Support\ApiResponse;
use App\Support\Month;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class BudgetController extends Controller
{
    public function __construct(private BudgetService $budgets) {}

    public function index(Request $request): JsonResponse
    {
        $request->validate(['month' => ['nullable', 'date_format:Y-m'], 'category_id' => ['nullable', 'integer']]);
        $user = $request->user();
        $month = $request->query('month', Month::current($user->timezone));

        $paginator = $user->budgets()->with('category')
            ->where('month', $month)
            ->when($request->query('category_id'), fn ($q, $c) => $q->where('category_id', $c))
            ->orderByRaw('category_id IS NULL DESC')->orderBy('id')
            ->paginate(min(100, (int) $request->query('per_page', 50)));

        $this->budgets->withSpending($user, $paginator->getCollection());

        return ApiResponse::paginated($paginator, BudgetResource::class);
    }

    public function store(BudgetRequest $request): JsonResponse
    {
        $budget = $request->user()->budgets()->create($request->validated());

        return ApiResponse::created($this->present($request, $budget), 'تم حفظ الميزانية');
    }

    public function show(Request $request, int $id): JsonResponse
    {
        return ApiResponse::success($this->present($request, $request->user()->budgets()->findOrFail($id)));
    }

    public function update(BudgetRequest $request, int $id): JsonResponse
    {
        $budget = $request->user()->budgets()->findOrFail($id);
        $budget->update($request->validated());

        return ApiResponse::success($this->present($request, $budget), 'تم تحديث الميزانية');
    }

    public function destroy(Request $request, int $id): JsonResponse
    {
        $request->user()->budgets()->findOrFail($id)->delete();

        return ApiResponse::success(null, 'تم حذف الميزانية');
    }

    private function present(Request $request, Budget $budget): BudgetResource
    {
        $this->budgets->withSpending($request->user(), collect([$budget->load('category')]));

        return BudgetResource::make($budget);
    }
}
