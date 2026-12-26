<?php

namespace App\Services;

use App\Enums\TransactionType;
use App\Http\Resources\TransactionResource;
use App\Models\Account;
use App\Models\Category;
use App\Models\Transaction;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

/**
 * Idempotent offline batch sync.
 *
 * - Each change is keyed by client_uuid; replaying the same batch is a no-op.
 * - Conflicts are last-write-wins on updated_at: if the server copy is newer than the
 *   client's edit, the server copy is kept and returned in `server_changes`.
 * - A change carrying deleted_at soft-deletes; a later change without it restores.
 * - Invalid items are rejected individually; the rest of the batch still applies.
 */
class TransactionSyncService
{
    /**
     * @param  list<array<string, mixed>>  $changes
     * @return array<string, mixed>
     */
    public function sync(User $user, array $changes, ?string $lastSyncedAt): array
    {
        $serverTime = now();
        $applied = $skipped = $rejected = [];
        $touchedAccounts = [];

        $accountIds = $user->accounts()->pluck('id')->all();
        $categoryIds = Category::visibleTo($user)->pluck('id')->all();

        Transaction::withoutEvents(function () use ($user, $changes, $accountIds, $categoryIds, &$applied, &$skipped, &$rejected, &$touchedAccounts) {
            foreach ($changes as $index => $change) {
                $validator = Validator::make($change, [
                    'client_uuid' => ['required', 'uuid'],
                    'account_id' => ['required', 'integer', Rule::in($accountIds)],
                    'category_id' => ['nullable', 'integer', Rule::in($categoryIds)],
                    'type' => ['required', Rule::enum(TransactionType::class)],
                    'amount_minor' => ['required', 'integer', 'min:1', 'max:999999999999'],
                    'notes' => ['nullable', 'string', 'max:500'],
                    'occurred_at' => ['required', 'date'],
                    'updated_at' => ['required', 'date'],
                    'deleted_at' => ['nullable', 'date'],
                ]);

                if ($validator->fails()) {
                    $rejected[] = ['index' => $index, 'client_uuid' => $change['client_uuid'] ?? null, 'errors' => $validator->errors()->toArray()];
                    continue;
                }

                $data = $validator->validated();
                $uuid = strtolower($data['client_uuid']);

                DB::transaction(function () use ($user, $data, $uuid, $index, &$applied, &$skipped, &$rejected, &$touchedAccounts) {
                    $existing = Transaction::withTrashed()->where('client_uuid', $uuid)->lockForUpdate()->first();

                    if ($existing && $existing->user_id !== $user->id) {
                        $rejected[] = ['index' => $index, 'client_uuid' => $uuid, 'errors' => ['client_uuid' => ['المعرّف مستخدم بالفعل']]];

                        return;
                    }

                    if ($existing && $existing->kind !== \App\Enums\TransactionKind::Regular) {
                        // Debt cash legs / adjustments are owned by the debts screen or an import.
                        $rejected[] = ['index' => $index, 'client_uuid' => $uuid, 'errors' => ['client_uuid' => ['المعاملة دي متتعدّلش من هنا']]];

                        return;
                    }

                    $clientUpdatedAt = CarbonImmutable::parse($data['updated_at']);

                    if ($existing && $existing->updated_at->greaterThanOrEqualTo($clientUpdatedAt)) {
                        $skipped[] = $uuid; // server copy is same-age or newer — keep it (makes replays no-ops)

                        return;
                    }

                    $tx = $existing ?? new Transaction(['user_id' => $user->id, 'client_uuid' => $uuid]);
                    $oldAccount = $tx->account_id;

                    $tx->fill([
                        'account_id' => $data['account_id'],
                        'category_id' => $data['category_id'] ?? null,
                        'type' => $data['type'],
                        'amount_minor' => $data['amount_minor'],
                        'notes' => $data['notes'] ?? null,
                        'occurred_at' => CarbonImmutable::parse($data['occurred_at'])->setTimezone(config('app.timezone')),
                    ]);
                    $tx->deleted_at = isset($data['deleted_at']) ? CarbonImmutable::parse($data['deleted_at']) : null;
                    $tx->updated_at = now();
                    $tx->save();

                    $touchedAccounts[] = $tx->account_id;
                    $touchedAccounts[] = $oldAccount;
                    $applied[] = $uuid;
                });
            }
        });

        Account::recalculate(...array_map('intval', array_filter($touchedAccounts)));

        $serverChanges = Transaction::withTrashed()
            ->where('user_id', $user->id)
            ->when($lastSyncedAt, fn ($q) => $q->where('updated_at', '>', CarbonImmutable::parse($lastSyncedAt)))
            ->with(['category', 'account'])
            ->orderBy('updated_at')
            ->limit(2000)
            ->get();

        return [
            'applied' => $applied,
            'skipped' => $skipped,
            'rejected' => $rejected,
            'server_changes' => TransactionResource::collection($serverChanges)->resolve(request()),
            'accounts' => \App\Http\Resources\AccountResource::collection($user->accounts()->get())->resolve(request()),
            'server_time' => $serverTime->toIso8601String(),
        ];
    }
}
