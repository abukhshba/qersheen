<?php

namespace App\Services;

use App\Enums\TransactionKind;
use App\Models\Account;
use App\Models\Debt;
use App\Models\DebtEntry;
use App\Models\Transaction;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Recording loans, repayments and receivables. Every cash movement is written as a pair in
 * one DB transaction: a debt entry (what is outstanding) + a `debt`-kind transaction on the
 * chosen account (the cash), so the account balance and the debt balance can never drift.
 */
class DebtService
{
    /** Which movements make sense for each side, and whether they move cash. */
    public const ENTRY_TYPES = [
        Debt::PAYABLE => ['borrow' => true, 'repay' => true, 'charge' => false],
        Debt::RECEIVABLE => ['lend' => true, 'collect' => true],
    ];

    public function create(User $user, array $data): Debt
    {
        return DB::transaction(function () use ($user, $data) {
            $debt = $user->debts()->create([
                'name' => $data['name'],
                'direction' => $data['direction'],
                'balance_known' => true,
                'balance_minor' => 0,
                'notes' => $data['notes'] ?? null,
            ]);
            if (! empty($data['opening_balance_minor'])) {
                // An amount owed from before the app: no cash moves now.
                $debt->entries()->create([
                    'user_id' => $user->id, 'entry_type' => 'opening', 'amount_minor' => (int) $data['opening_balance_minor'],
                    'occurred_at' => now(), 'notes' => 'رصيد سابق', 'client_uuid' => (string) \Illuminate\Support\Str::uuid(),
                ]);
            }
            $debt->recalculateBalance();

            return $debt;
        });
    }

    /** @return array{0: DebtEntry, 1: bool} the entry and whether it was newly created */
    public function record(User $user, Debt $debt, array $data): array
    {
        return DB::transaction(function () use ($user, $debt, $data) {
            $uuid = strtolower($data['client_uuid']);
            if ($existing = DebtEntry::query()->where('client_uuid', $uuid)->first()) {
                if ($existing->user_id !== $user->id || $existing->debt_id !== $debt->id) {
                    throw ValidationException::withMessages(['client_uuid' => 'المعرّف مستخدم بالفعل']);
                }

                return [$existing, false]; // replayed request: idempotent
            }

            $debt = Debt::query()->lockForUpdate()->findOrFail($debt->id);
            $type = $data['entry_type'];
            $movesCash = self::ENTRY_TYPES[$debt->direction][$type] ?? null;
            if ($movesCash === null) {
                throw ValidationException::withMessages(['entry_type' => 'نوع الحركة ده مش مناسب للدين ده']);
            }
            $amount = (int) $data['amount_minor'];
            $decreases = in_array($type, ['repay', 'collect'], true);
            if ($decreases && $debt->balance_known && $amount > (int) $debt->balance_minor) {
                throw ValidationException::withMessages(['amount_minor' => 'المبلغ أكبر من المتبقي ('.number_format($debt->balance_minor / 100, 2).' ج.م)']);
            }
            $occurredAt = CarbonImmutable::parse($data['occurred_at'] ?? now())->setTimezone(config('app.timezone'));

            $tx = null;
            if ($movesCash) {
                $account = Account::query()->where('user_id', $user->id)->findOrFail($data['account_id']);
                $cashIn = in_array($type, ['borrow', 'collect'], true);
                $tx = Transaction::create([
                    'user_id' => $user->id, 'account_id' => $account->id, 'category_id' => null,
                    'type' => $cashIn ? 'income' : 'expense', 'kind' => TransactionKind::Debt->value,
                    'amount_minor' => $amount, 'occurred_at' => $occurredAt,
                    'notes' => mb_substr($this->describe($debt, $type).(! empty($data['notes']) ? ' — '.$data['notes'] : ''), 0, 500),
                    'client_uuid' => (string) \Illuminate\Support\Str::uuid(),
                ]); // the observer recalculates the account balance
            }

            $entry = $debt->entries()->create([
                'user_id' => $user->id, 'transaction_id' => $tx?->id, 'entry_type' => $type,
                'amount_minor' => $decreases ? -$amount : $amount, 'occurred_at' => $occurredAt,
                'notes' => $data['notes'] ?? null, 'client_uuid' => $uuid,
            ]);
            $debt->recalculateBalance();

            return [$entry, true];
        });
    }

    /** Undo a mistaken entry: removes it and its cash transaction, then recomputes both balances. */
    public function deleteEntry(Debt $debt, DebtEntry $entry): void
    {
        DB::transaction(function () use ($debt, $entry) {
            $tx = $entry->transaction_id ? Transaction::query()->find($entry->transaction_id) : null;
            $entry->delete();
            $tx?->delete(); // soft delete: offline clients receive the deletion on their next sync
            $debt->recalculateBalance();
        });
    }

    private function describe(Debt $debt, string $type): string
    {
        return match ($type) {
            'borrow' => "استلاف من {$debt->name}",
            'repay' => "سداد لـ {$debt->name}",
            'lend' => "سلفة لـ {$debt->name}",
            'collect' => "{$debt->name} رجّع فلوس",
            default => $debt->name,
        };
    }
}
