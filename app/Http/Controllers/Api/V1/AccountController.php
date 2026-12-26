<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\AccountRequest;
use App\Http\Resources\AccountResource;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class AccountController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $query = $request->user()->accounts()
            ->when($request->query('type'), fn ($q, $t) => $q->where('type', $t))
            ->orderBy('id');

        return ApiResponse::paginated($query->paginate(min(100, (int) $request->query('per_page', 50))), AccountResource::class);
    }

    public function store(AccountRequest $request): JsonResponse
    {
        $opening = (int) $request->input('balance_minor', 0);
        $account = $request->user()->accounts()->create([
            ...$request->safe()->only(['name', 'type']),
            'opening_balance_minor' => $opening,
            'balance_minor' => $opening,
        ]);

        return ApiResponse::created(AccountResource::make($account));
    }

    public function show(Request $request, int $id): JsonResponse
    {
        return ApiResponse::success(AccountResource::make($request->user()->accounts()->findOrFail($id)));
    }

    public function update(AccountRequest $request, int $id): JsonResponse
    {
        $account = $request->user()->accounts()->findOrFail($id);

        DB::transaction(function () use ($request, $account) {
            $account->fill($request->safe()->only(['name', 'type']));
            if ($request->has('balance_minor')) {
                // User is correcting the *current* balance: back-solve the opening balance.
                $account->opening_balance_minor = (int) $request->input('balance_minor') - $account->transactionsNetMinor();
            }
            $account->save();
            $account->recalculateBalance();
        });

        return ApiResponse::success(AccountResource::make($account->fresh()), 'تم تحديث الحساب');
    }

    public function destroy(Request $request, int $id): JsonResponse
    {
        $account = $request->user()->accounts()->findOrFail($id);

        if ($account->transactions()->exists()) {
            return ApiResponse::error('لا يمكن حذف حساب عليه معاملات. احذف المعاملات أو انقلها أولاً.', 422, code: 'account_has_transactions');
        }
        if ($request->user()->accounts()->count() <= 1) {
            return ApiResponse::error('لازم يكون عندك حساب واحد على الأقل.', 422, code: 'last_account');
        }

        $account->delete();

        return ApiResponse::success(null, 'تم حذف الحساب');
    }
}
