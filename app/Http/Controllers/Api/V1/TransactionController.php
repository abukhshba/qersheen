<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\SyncTransactionsRequest;
use App\Http\Requests\Api\V1\TransactionIndexRequest;
use App\Http\Requests\Api\V1\TransactionRequest;
use App\Http\Resources\TransactionResource;
use App\Services\TransactionSyncService;
use App\Support\ApiResponse;
use App\Support\Month;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

class TransactionController extends Controller
{
    public function index(TransactionIndexRequest $request): JsonResponse
    {
        $user = $request->user();
        $f = $request->validated();
        $tz = $user->timezone;

        $query = $user->transactions()->with(['category', 'account'])
            ->when($f['month'] ?? null, fn ($q, $m) => $q->between(...Month::range($m, $tz)))
            ->when($f['from'] ?? null, fn ($q, $d) => $q->where('occurred_at', '>=', CarbonImmutable::parse($d, $tz)->startOfDay()))
            ->when($f['to'] ?? null, fn ($q, $d) => $q->where('occurred_at', '<=', CarbonImmutable::parse($d, $tz)->endOfDay()))
            ->when($f['type'] ?? null, fn ($q, $t) => $q->where('type', $t))
            ->when($f['category_id'] ?? null, fn ($q, $c) => $q->where('category_id', $c))
            ->when($f['account_id'] ?? null, fn ($q, $a) => $q->where('account_id', $a))
            ->when($f['q'] ?? null, fn ($q, $s) => $q->where(fn ($q) => $q
                ->where('notes', 'like', '%'.addcslashes($s, '%_').'%')
                ->orWhereHas('category', fn ($c) => $c->where('name_ar', 'like', '%'.addcslashes($s, '%_').'%'))))
            ->latest('occurred_at')->latest('id');

        return ApiResponse::paginated($query->paginate($f['per_page'] ?? 20), TransactionResource::class);
    }

    public function store(TransactionRequest $request): JsonResponse
    {
        $user = $request->user();
        $uuid = strtolower($request->input('client_uuid') ?: (string) Str::uuid());

        // Idempotent create: retrying the same client_uuid returns the original row.
        if ($existing = $user->transactions()->withTrashed()->where('client_uuid', $uuid)->first()) {
            return ApiResponse::success(TransactionResource::make($existing->load(['category', 'account'])), 'المعاملة مسجلة بالفعل');
        }

        $tx = $user->transactions()->create([
            ...$request->safe()->except('client_uuid'),
            'client_uuid' => $uuid,
            'occurred_at' => $request->filled('occurred_at') ? CarbonImmutable::parse($request->input('occurred_at'))->setTimezone(config('app.timezone')) : now(),
        ]);

        return ApiResponse::created(TransactionResource::make($tx->load(['category', 'account'])), 'تم تسجيل المعاملة');
    }

    public function show(Request $request, int $id): JsonResponse
    {
        return ApiResponse::success(TransactionResource::make($request->user()->transactions()->with(['category', 'account'])->findOrFail($id)));
    }

    public function update(TransactionRequest $request, int $id): JsonResponse
    {
        $tx = $request->user()->transactions()->findOrFail($id);
        if ($locked = $this->lockedResponse($tx)) {
            return $locked;
        }
        $data = $request->safe()->except('client_uuid');
        if (isset($data['occurred_at'])) {
            $data['occurred_at'] = CarbonImmutable::parse($data['occurred_at'])->setTimezone(config('app.timezone'));
        }
        $tx->update($data);

        return ApiResponse::success(TransactionResource::make($tx->load(['category', 'account'])), 'تم تعديل المعاملة');
    }

    public function destroy(Request $request, int $id): JsonResponse
    {
        $tx = $request->user()->transactions()->findOrFail($id);
        if ($locked = $this->lockedResponse($tx)) {
            return $locked;
        }
        $tx->delete();

        return ApiResponse::success(null, 'تم حذف المعاملة');
    }

    /** Debt cash legs and reconciliation adjustments are managed elsewhere; editing them here would desync balances. */
    private function lockedResponse(\App\Models\Transaction $tx): ?JsonResponse
    {
        return $tx->kind === \App\Enums\TransactionKind::Regular ? null : ApiResponse::error(
            $tx->kind === \App\Enums\TransactionKind::Debt ? 'المعاملة دي جزء من دين أو سلفة. عدّلها من شاشة الديون والسلف.' : 'دي تسوية رصيد ومينفعش تتعدّل من هنا.',
            422, code: 'transaction_locked',
        );
    }

    public function sync(SyncTransactionsRequest $request, TransactionSyncService $sync): JsonResponse
    {
        $result = $sync->sync($request->user(), $request->input('changes', []), $request->input('last_synced_at'));

        return ApiResponse::success($result, 'تمت المزامنة');
    }
}
