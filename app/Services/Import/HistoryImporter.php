<?php

namespace App\Services\Import;

use App\Enums\TransactionKind;
use App\Models\Account;
use App\Models\Budget;
use App\Models\Category;
use App\Models\Debt;
use App\Models\DebtEntry;
use App\Models\ImportBatch;
use App\Models\Transaction;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Ramsey\Uuid\Uuid;
use RuntimeException;

/**
 * Imports an owner-supplied finance history into ONE existing user and cash account.
 *
 *  - plan():     pure computation + read-only lookups. Nothing is written. This is the dry run.
 *  - commit():   writes the plan inside one DB transaction, verifies the resulting balances and
 *                rolls everything back if they differ from the plan. Idempotent: every row has a
 *                deterministic client_uuid derived from (batch, date, position), so a re-run inserts
 *                only what is missing.
 *  - rollback(): removes exactly what the batch created (by import_batch + the batch manifest).
 *
 * Amounts in the data file are whole EGP; the database stores minor units (piasters).
 */
class HistoryImporter
{
    private const TZ = 'Africa/Cairo';
    private const UUID_NS = '6f3c1d2e-8a4b-5c6d-9e0f-1a2b3c4d5e6f';

    public function __construct(private readonly array $data) {}

    public function batch(): string
    {
        return $this->data['batch'];
    }

    /** @return array<string, mixed> */
    public function plan(User $user, Account $account): array
    {
        if ($account->user_id !== $user->id) {
            throw new RuntimeException("Account {$account->id} does not belong to user {$user->id}.");
        }

        $batch = $this->batch();
        $year = (int) $this->data['year'];
        $rows = $this->data['rows'];
        $problems = [];

        // ── Ordering + ids ──
        $byId = [];
        $prev = '';
        foreach ($rows as $i => $r) {
            if ($r['d'] < $prev) {
                throw new RuntimeException("Row {$i} ({$r['d']}) is dated before the previous row ({$prev}).");
            }
            $prev = $r['d'];
            if (isset($r['id'])) {
                $byId[$r['id']] = $i;
            }
        }

        // ── Categories: reuse system / existing own categories; create only what is missing ──
        $categories = [];
        foreach ($this->data['categories'] as $key => $c) {
            if (isset($c['system'])) {
                $found = Category::query()->whereNull('user_id')->where('name_en', $c['system'])->where('type', $c['type'])->first();
                if (! $found) {
                    throw new RuntimeException("System category '{$c['system']}' not found.");
                }
                $categories[$key] = ['id' => $found->id, 'name_ar' => $found->name_ar, 'create' => false, 'def' => $c];
            } else {
                $found = Category::query()->where('user_id', $user->id)->where('name_ar', $c['name_ar'])->where('type', $c['type'])->first();
                $categories[$key] = ['id' => $found?->id, 'name_ar' => $c['name_ar'], 'create' => ! $found, 'def' => $c];
            }
        }

        // ── Debts: reuse by name on this profile ──
        $debts = [];
        foreach ($this->data['debts'] as $key => $d) {
            $found = Debt::query()->where('user_id', $user->id)->where('name', $d['name'])->first();
            $debts[$key] = ['id' => $found?->id, 'create' => ! $found, 'def' => $d + ['balance_known' => true],
                'existing_entries' => $found ? $found->entries()->where(fn ($q) => $q->whereNull('import_batch')->orWhere('import_batch', '!=', $batch))->count() : 0];
            if ($found && $debts[$key]['existing_entries'] > 0) {
                $problems[] = "Debt '{$d['name']}' already has {$debts[$key]['existing_entries']} entries outside this batch — balances would double count.";
            }
        }

        // ── Baseline: account opening + live non-batch transactions before the import window ──
        $windowStart = CarbonImmutable::parse("{$year}-{$rows[0]['d']} 00:00", self::TZ);
        $foreign = Transaction::query()->where('user_id', $user->id)->where('account_id', $account->id)
            ->where(fn ($q) => $q->whereNull('import_batch')->orWhere('import_batch', '!=', $batch));
        $net = fn ($q) => (int) $q->selectRaw("COALESCE(SUM(CASE WHEN type = 'income' THEN amount_minor ELSE -amount_minor END),0) AS n")->value('n');
        $baselineMinor = $account->opening_balance_minor + $net((clone $foreign)->where('occurred_at', '<', $windowStart));
        $overlap = (clone $foreign)->where('occurred_at', '>=', $windowStart)->orderBy('occurred_at')->get();
        $overlapNetMinor = $overlap->sum(fn ($t) => $t->type->value === 'income' ? $t->amount_minor : -$t->amount_minor);
        if ($overlap->isNotEmpty()) {
            $problems[] = "{$overlap->count()} existing transaction(s) on this account fall inside the import window.";
        }

        // ── Walk the ledger ──
        $cashEffect = function (array $r) {
            return match ($r['t']) {
                'expense' => -$r['amt'],
                'income', 'adjust' => $r['amt'],
                'debt' => in_array($r['op'], ['borrow', 'collect'], true) ? $r['amt'] : -$r['amt'],
                'reconcile' => $r['amt'] ?? throw new RuntimeException('Unresolved reconcile'),
                default => 0,
            };
        };
        $debtEffect = fn (array $r) => match ($r['t']) {
            'charge', 'open_debt' => $r['amt'],
            'debt' => match ($r['op']) { 'borrow', 'lend' => $r['amt'], 'repay', 'collect' => -$r['amt'] },
            default => 0,
        };

        $cash = intdiv($baselineMinor, 100);
        if ($baselineMinor % 100 !== 0) {
            $problems[] = 'Baseline has piasters; checkpoints are compared in whole EGP.';
        }
        $debtBal = array_fill_keys(array_keys($debts), 0);
        $tx = $entries = $checks = $debtChecks = [];
        $seqByDate = [];
        $txKeyByRow = [];

        foreach ($rows as $i => &$r) {
            if ($r['t'] === 'reconcile') {
                if ($r['at'] === 'self') {
                    $r['amt'] = $r['target'] - $cash;
                } else {
                    $j = $byId[$r['at']] ?? throw new RuntimeException("Unknown checkpoint {$r['at']}");
                    $ahead = 0;
                    for ($k = $i + 1; $k < $j; $k++) {
                        if ($rows[$k]['t'] === 'reconcile') {
                            throw new RuntimeException("Reconcile at row {$i} spans another reconcile.");
                        }
                        $ahead += $cashEffect($rows[$k]);
                    }
                    $r['amt'] = $r['target'] - ($cash + $ahead);
                }
            }
            if ($r['t'] === 'open_debt') {
                $j = $byId[$r['at']] ?? throw new RuntimeException("Unknown checkpoint {$r['at']}");
                $ahead = 0;
                for ($k = $i + 1; $k < $j; $k++) {
                    if (($rows[$k]['debt'] ?? null) === $r['debt'] && $rows[$k]['t'] !== 'debt_check') {
                        $ahead += $debtEffect($rows[$k]);
                    }
                }
                $r['amt'] = $rows[$j]['expected'] - ($debtBal[$r['debt']] + $ahead);
            }

            if ($r['t'] === 'check') {
                $excluded = array_sum(array_map(fn ($id) => $cashEffect($rows[$byId[$id]]), $r['exclude'] ?? []));
                $actual = $cash - $excluded;
                $checks[] = ['id' => $r['id'], 'label' => $r['label'], 'date' => $r['d'], 'expected' => $r['expected'], 'actual' => $actual, 'ok' => $actual === $r['expected']];
                continue;
            }
            if ($r['t'] === 'debt_check') {
                $actual = $debtBal[$r['debt']];
                $debtChecks[] = ['id' => $r['id'], 'label' => $r['label'], 'debt' => $r['debt'], 'date' => $r['d'], 'expected' => $r['expected'], 'actual' => $actual, 'ok' => $actual === $r['expected']];
                continue;
            }

            // Stored row: deterministic position-based key and time (times only keep the reported order).
            $seq = $seqByDate[$r['d']] = ($seqByDate[$r['d']] ?? -1) + 1;
            $at = CarbonImmutable::parse("{$year}-{$r['d']} 10:00", self::TZ)->addMinutes(15 * $seq);
            $key = "{$r['d']}#{$seq}";
            $uuid = Uuid::uuid5(self::UUID_NS, "{$batch}:{$key}")->toString();

            $c = $cashEffect($r);
            $cash += $c;
            if (isset($r['debt'])) {
                $debtBal[$r['debt']] += $debtEffect($r);
            }

            $isCash = in_array($r['t'], ['expense', 'income', 'debt', 'adjust', 'reconcile'], true);
            if ($isCash) {
                if ($c === 0) {
                    continue; // a reconcile that resolves to zero needs no row
                }
                $kind = match ($r['t']) { 'debt' => TransactionKind::Debt, 'adjust', 'reconcile' => TransactionKind::Adjustment, default => TransactionKind::Regular };
                $tx[] = [
                    'key' => $key, 'uuid' => $uuid, 'row' => $i, 'date' => "{$year}-{$r['d']}", 'at' => $at,
                    'type' => $c > 0 ? 'income' : 'expense', 'kind' => $kind->value, 'amount' => abs($c),
                    'cat' => $r['cat'] ?? null, 'debt' => $r['debt'] ?? null, 'op' => $r['op'] ?? null,
                    'notes' => $this->notes($r), 'fixed' => ! empty($r['fixed']), 'capital' => ! empty($r['capital']),
                    'review' => ! empty($r['review']), 'span' => $r['span'] ?? null, 'corrected_from' => $r['corrected_from'] ?? null,
                    'balance_after' => $cash,
                ];
                $txKeyByRow[$i] = $key;
            }
            if (isset($r['debt'])) {
                $entries[] = [
                    'key' => $key, 'uuid' => Uuid::uuid5(self::UUID_NS, "{$batch}:{$key}:debt")->toString(), 'row' => $i,
                    'debt' => $r['debt'], 'entry_type' => $r['t'] === 'debt' ? $r['op'] : ($r['t'] === 'open_debt' ? 'opening' : 'charge'),
                    'amount' => $debtEffect($r), 'at' => $at, 'date' => "{$year}-{$r['d']}", 'notes' => $this->notes($r),
                    'tx_key' => $txKeyByRow[$i] ?? null, 'balance_after' => $debtBal[$r['debt']],
                ];
            }
        }
        unset($r);

        // ── Idempotency + duplicate detection against what is already stored ──
        $existing = Transaction::withTrashed()->whereIn('client_uuid', array_column($tx, 'uuid'))->get()->keyBy('client_uuid');
        foreach ($tx as &$t) {
            $e = $existing[$t['uuid']] ?? null;
            if ($e && $e->user_id !== $user->id) {
                throw new RuntimeException("client_uuid {$t['uuid']} belongs to another user. Aborting.");
            }
            $t['status'] = ! $e ? 'new' : ($e->trashed() ? 'deleted-after-import' : 'already-imported');
            if ($t['status'] === 'deleted-after-import') {
                $problems[] = "Imported row {$t['key']} was deleted afterwards; it will not be re-created and balances will not match.";
            }
            $day = CarbonImmutable::parse($t['date'], self::TZ);
            $t['duplicates'] = $t['status'] !== 'new' ? [] : Transaction::query()
                ->where('user_id', $user->id)
                ->where(fn ($q) => $q->whereNull('import_batch')->orWhere('import_batch', '!=', $batch))
                ->where('type', $t['type'])->where('amount_minor', $t['amount'] * 100)
                ->where('occurred_at', '>=', $day)->where('occurred_at', '<', $day->addDay())
                ->pluck('id')->all();
            if ($t['duplicates']) {
                $problems[] = "Possible duplicate of existing transaction(s) #".implode(', #', $t['duplicates'])." for {$t['date']} {$t['type']} {$t['amount']}.";
            }
        }
        unset($t);
        $existingEntries = DebtEntry::query()->whereIn('client_uuid', array_column($entries, 'uuid'))->pluck('client_uuid')->flip();
        foreach ($entries as &$e) {
            $e['status'] = isset($existingEntries[$e['uuid']]) ? 'already-imported' : 'new';
        }
        unset($e);

        // ── Final position ──
        $liabilities = $receivables = 0;
        foreach ($debts as $key => $d) {
            if (! $d['def']['balance_known']) {
                continue;
            }
            $d['def']['direction'] === Debt::RECEIVABLE ? $receivables += $debtBal[$key] : $liabilities += $debtBal[$key];
        }
        $final = ['cash' => $cash, 'receivables' => $receivables, 'liabilities' => $liabilities, 'net' => $cash + $receivables - $liabilities];
        foreach ($this->data['expect'] ?? [] as $k => $v) {
            if ($final[$k] !== $v) {
                $problems[] = "Final {$k} would be {$final[$k]}, expected {$v}.";
            }
        }
        foreach (array_merge($checks, $debtChecks) as $chk) {
            if (! $chk['ok']) {
                $problems[] = "Checkpoint {$chk['id']} ({$chk['label']}): ledger {$chk['actual']} ≠ confirmed {$chk['expected']}.";
            }
        }

        return compact('batch', 'categories', 'debts', 'tx', 'entries', 'checks', 'debtChecks', 'debtBal', 'final', 'problems', 'overlap')
            + ['user' => $user, 'account' => $account, 'baseline_minor' => $baselineMinor, 'overlap_net_minor' => $overlapNetMinor, 'source' => $this->data['source']];
    }

    /** Write the plan. Refuses if the dry run found any problem. Returns counts of rows written. */
    public function commit(array $plan): array
    {
        if ($plan['problems']) {
            throw new RuntimeException("Refusing to commit: the dry run reported problems.\n- ".implode("\n- ", $plan['problems']));
        }
        /** @var User $user */
        $user = $plan['user'];
        /** @var Account $account */
        $account = $plan['account'];
        $batch = $plan['batch'];

        return DB::transaction(function () use ($plan, $user, $account, $batch) {
            $written = ['categories' => 0, 'debts' => 0, 'transactions' => 0, 'debt_entries' => 0];
            $manifest = ImportBatch::query()->where('batch', $batch)->lockForUpdate()->first();
            if ($manifest && $manifest->user_id !== $user->id) {
                throw new RuntimeException("Batch {$batch} belongs to another user.");
            }
            $createdCats = $manifest?->created_category_ids ?? [];

            $catIds = [];
            foreach ($plan['categories'] as $key => $c) {
                if ($c['create']) {
                    $cat = Category::create(['user_id' => $user->id] + array_intersect_key($c['def'], array_flip(['name_ar', 'name_en', 'type', 'icon', 'color'])));
                    $createdCats[] = $cat->id;
                    $written['categories']++;
                    $catIds[$key] = $cat->id;
                } else {
                    $catIds[$key] = $c['id'];
                }
            }

            $debtModels = [];
            foreach ($plan['debts'] as $key => $d) {
                $debtModels[$key] = $d['create']
                    ? tap(Debt::create(['user_id' => $user->id, 'name' => $d['def']['name'], 'direction' => $d['def']['direction'],
                        'balance_known' => $d['def']['balance_known'], 'notes' => $d['def']['notes'] ?? null, 'import_batch' => $batch]),
                        function () use (&$written) { $written['debts']++; })
                    : Debt::findOrFail($d['id']);
            }

            $txIds = [];
            Transaction::withoutEvents(function () use ($plan, $user, $account, $batch, $catIds, &$txIds, &$written) {
                foreach ($plan['tx'] as $t) {
                    if ($t['status'] !== 'new') {
                        $txIds[$t['key']] = Transaction::withTrashed()->where('client_uuid', $t['uuid'])->value('id');
                        continue;
                    }
                    $txIds[$t['key']] = Transaction::create([
                        'user_id' => $user->id, 'account_id' => $account->id,
                        'category_id' => $t['cat'] ? $catIds[$t['cat']] : null,
                        'type' => $t['type'], 'kind' => $t['kind'], 'amount_minor' => $t['amount'] * 100,
                        'notes' => $t['notes'], 'occurred_at' => $t['at'], 'client_uuid' => $t['uuid'], 'import_batch' => $batch,
                    ])->id;
                    $written['transactions']++;
                }
            });

            foreach ($plan['entries'] as $e) {
                if ($e['status'] !== 'new') {
                    continue;
                }
                DebtEntry::create([
                    'debt_id' => $debtModels[$e['debt']]->id, 'user_id' => $user->id,
                    'transaction_id' => $e['tx_key'] ? $txIds[$e['tx_key']] : null,
                    'entry_type' => $e['entry_type'], 'amount_minor' => $e['amount'] * 100, 'occurred_at' => $e['at'],
                    'notes' => $e['notes'], 'client_uuid' => $e['uuid'], 'import_batch' => $batch,
                ]);
                $written['debt_entries']++;
            }

            // Recompute cached balances from the ledger (never hardcoded), then verify against the plan.
            Account::recalculate($account->id);
            foreach ($debtModels as $d) {
                $d->recalculateBalance();
            }
            $expectedMinor = $plan['final']['cash'] * 100 + $plan['overlap_net_minor'];
            $actualMinor = (int) $account->fresh()->balance_minor;
            if ($actualMinor !== $expectedMinor) {
                throw new RuntimeException("Post-import cash {$actualMinor} ≠ planned {$expectedMinor}. Rolled back.");
            }
            foreach ($debtModels as $key => $d) {
                $d->refresh();
                if ($d->balance_known && $d->balance_minor !== $plan['debtBal'][$key] * 100) {
                    throw new RuntimeException("Post-import debt '{$d->name}' {$d->balance_minor} ≠ planned. Rolled back.");
                }
            }

            ImportBatch::updateOrCreate(['batch' => $batch], [
                'user_id' => $user->id, 'account_id' => $account->id, 'source' => $plan['source'],
                'created_category_ids' => array_values(array_unique($createdCats)),
                'summary' => ['final' => $plan['final'], 'transactions' => count($plan['tx']), 'debt_entries' => count($plan['entries'])],
                'committed_at' => now(),
            ]);

            return $written;
        });
    }

    /** Undo a committed batch for this user. Returns counts of rows removed. */
    public static function rollback(User $user, string $batch): array
    {
        $manifest = ImportBatch::query()->where('batch', $batch)->where('user_id', $user->id)->first();
        if (! $manifest) {
            throw new RuntimeException("No committed batch '{$batch}' for user {$user->id}.");
        }

        return DB::transaction(function () use ($user, $batch, $manifest) {
            $removed = [];
            $removed['debt_entries'] = DebtEntry::query()->where('user_id', $user->id)->where('import_batch', $batch)->delete();

            $txQuery = Transaction::withTrashed()->where('user_id', $user->id)->where('import_batch', $batch);
            $accountIds = (clone $txQuery)->distinct()->pluck('account_id')->all();
            $removed['transactions'] = (clone $txQuery)->forceDelete();

            $debts = Debt::query()->where('user_id', $user->id)->where('import_batch', $batch)->get();
            $removed['debts'] = 0;
            foreach ($debts as $d) {
                if ($d->entries()->exists()) {
                    $d->recalculateBalance(); // has entries added outside this batch: keep it
                } else {
                    $d->delete();
                    $removed['debts']++;
                }
            }

            $removed['categories'] = 0;
            foreach (Category::query()->where('user_id', $user->id)->whereIn('id', $manifest->created_category_ids ?? [])->get() as $c) {
                $inUse = Transaction::withTrashed()->where('category_id', $c->id)->exists() || Budget::query()->where('category_id', $c->id)->exists();
                if (! $inUse) {
                    $c->delete();
                    $removed['categories']++;
                }
            }

            Account::recalculate(...$accountIds);
            $manifest->delete();

            return $removed;
        });
    }

    private function notes(array $r): ?string
    {
        $note = $r['note'] ?? null;
        if (! empty($r['review']) && $note && ! str_contains($note, 'للمراجعة')) {
            $note .= ' (للمراجعة)';
        }

        return $note ? mb_substr($note, 0, 500) : null;
    }
}
