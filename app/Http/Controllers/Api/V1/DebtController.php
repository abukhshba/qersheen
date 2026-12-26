<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\DebtEntryRequest;
use App\Http\Requests\Api\V1\DebtRequest;
use App\Http\Resources\DebtResource;
use App\Models\Debt;
use App\Services\DebtService;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Personal liabilities and receivables. Balances are always Σ of each debt's entries. */
class DebtController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $user = $request->user();
        $debts = $user->debts()->withCount('entries')->withMax('entries', 'occurred_at')
            ->orderByDesc('balance_minor')->orderBy('id')->get();

        $known = $debts->where('balance_known', true);
        $liabilities = (int) $known->where('direction', Debt::PAYABLE)->sum('balance_minor');
        $receivables = (int) $known->where('direction', Debt::RECEIVABLE)->sum('balance_minor');
        $cash = (int) $user->accounts()->sum('balance_minor');

        return ApiResponse::success([
            'items' => DebtResource::collection($debts)->resolve($request),
            'totals' => [
                'liabilities_minor' => $liabilities,
                'receivables_minor' => $receivables,
                'net_debt_minor' => $liabilities - $receivables,
                'cash_minor' => $cash,
                'net_position_minor' => $cash + $receivables - $liabilities,
                'unknown_balances' => $debts->where('balance_known', false)->count(),
            ],
        ]);
    }

    public function show(Request $request, int $id): JsonResponse
    {
        return ApiResponse::success($this->detail($request, $id));
    }

    public function store(DebtRequest $request, DebtService $debts): JsonResponse
    {
        $debt = $debts->create($request->user(), $request->validated());

        return ApiResponse::created($this->detail($request, $debt->id), 'تم إضافة '.$debt->name);
    }

    public function storeEntry(DebtEntryRequest $request, DebtService $debts, int $id): JsonResponse
    {
        $debt = $request->user()->debts()->findOrFail($id);
        [, $created] = $debts->record($request->user(), $debt, $request->validated());

        return $created
            ? ApiResponse::created($this->detail($request, $id), 'تم تسجيل الحركة')
            : ApiResponse::success($this->detail($request, $id), 'الحركة متسجّلة قبل كده');
    }

    public function destroyEntry(Request $request, DebtService $debts, int $id, int $entryId): JsonResponse
    {
        $debt = $request->user()->debts()->findOrFail($id);
        $debts->deleteEntry($debt, $debt->entries()->findOrFail($entryId));

        return ApiResponse::success($this->detail($request, $id), 'تم حذف الحركة');
    }

    /** @return array<string, mixed> */
    private function detail(Request $request, int $id): array
    {
        $debt = $request->user()->debts()->withCount('entries')->withMax('entries', 'occurred_at')
            ->with(['entries' => fn ($q) => $q->orderByDesc('occurred_at')->orderByDesc('id')])
            ->findOrFail($id);

        return DebtResource::make($debt)->resolve($request);
    }
}
