<?php

namespace App\Console\Commands;

use App\Enums\AccountType;
use App\Models\Account;
use App\Models\User;
use App\Services\DashboardService;
use App\Services\Import\HistoryImporter;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\File;
use Throwable;

/**
 * Dry run (default, writes nothing to the database):
 *   php artisan qershen:import-history database/imports/personal_history_2026_q4.php --user=you@example.com
 * Commit (after reviewing the dry run):
 *   php artisan qershen:import-history ... --user=... --commit
 * Undo a committed batch:
 *   php artisan qershen:import-history ... --user=... --rollback
 */
class ImportFinanceHistory extends Command
{
    protected $signature = 'qershen:import-history
        {file : PHP data file returning the history}
        {--user= : Existing user id, email or phone (never created)}
        {--account= : Cash account id (defaults to the user\'s cash account)}
        {--commit : Write to the database (otherwise dry run)}
        {--rollback : Undo this file\'s batch for the user}
        {--report= : Where to write the report (default storage/app/imports)}';

    protected $description = 'Import (or undo) an owner-supplied finance history into an existing profile';

    public function handle(): int
    {
        $file = base_path($this->argument('file'));
        if (! is_file($file)) {
            $file = $this->argument('file');
        }
        $importer = new HistoryImporter(require $file);

        $needle = (string) $this->option('user');
        $user = User::query()->where('id', ctype_digit($needle) ? (int) $needle : 0)
            ->orWhere('email', $needle)->orWhere('phone', $needle)->first();
        if ($needle === '' || ! $user) {
            $this->error('User not found. This command never creates users; pass --user=<id|email|phone> of the existing profile.');

            return self::FAILURE;
        }

        if ($this->option('rollback')) {
            $this->backup('before-rollback');
            $removed = HistoryImporter::rollback($user, $importer->batch());
            $this->info("Rolled back batch {$importer->batch()} for user #{$user->id}: ".json_encode($removed));
            $this->line('Cash balance now: '.number_format($user->accounts()->sum('balance_minor') / 100, 2).' EGP');

            return self::SUCCESS;
        }

        $account = $this->option('account')
            ? Account::query()->where('user_id', $user->id)->findOrFail((int) $this->option('account'))
            : Account::query()->where('user_id', $user->id)->where('type', AccountType::Cash->value)->orderBy('id')->firstOrFail();

        $plan = $importer->plan($user, $account);
        $report = $this->report($plan);

        if (! $this->option('commit')) {
            $path = $this->writeReport($plan['batch'].'-dry-run.txt', $report);
            $this->line($report);
            $this->newLine();
            $this->warn("DRY RUN — nothing was written. Report saved to {$path}");

            return $plan['problems'] ? self::FAILURE : self::SUCCESS;
        }

        try {
            $backup = $this->backup('before-commit');
            $written = $importer->commit($plan);
        } catch (Throwable $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $user->refresh();
        $dash = app(DashboardService::class)->summary($user, '2026-12');
        $after = $report."\n\n=== COMMITTED ===\nWritten: ".json_encode($written)
            ."\nDatabase backup: ".($backup ?? 'n/a (not SQLite — take a mysqldump first)')
            ."\nDashboard total_balance (all accounts): ".number_format($dash['total_balance_minor'] / 100, 2).' EGP'
            ."\nDashboard Dec 2026 income/expense (regular only): ".number_format($dash['total_income_minor'] / 100, 2).' / '.number_format($dash['total_expense_minor'] / 100, 2).' EGP'
            ."\nAll batch rows belong to user #{$user->id} ({$user->email}).";
        $path = $this->writeReport($plan['batch'].'-commit.txt', $after);
        $this->line($after);
        $this->info("Committed. Report saved to {$path}");

        return self::SUCCESS;
    }

    private function report(array $p): string
    {
        $m = fn (int|float $egp) => number_format($egp, 0);
        $o = [];
        $o[] = "QERSHEN HISTORY IMPORT — batch {$p['batch']}";
        $o[] = "Target: user #{$p['user']->id} {$p['user']->name} <{$p['user']->email}>, account #{$p['account']->id} {$p['account']->name}";
        $o[] = 'Account baseline before window (opening + earlier live transactions): '.$m($p['baseline_minor'] / 100).' EGP';

        // 1. Counts
        $o[] = "\n1) DRY-RUN COUNTS";
        $byKind = array_count_values(array_column($p['tx'], 'kind'));
        $byStatus = array_count_values(array_column($p['tx'], 'status'));
        $o[] = sprintf('   Cash transactions: %d  (regular %d, debt %d, adjustment %d)', count($p['tx']), $byKind['regular'] ?? 0, $byKind['debt'] ?? 0, $byKind['adjustment'] ?? 0);
        $o[] = '   Status: '.json_encode($byStatus);
        $o[] = sprintf('   Debt entries: %d  %s', count($p['entries']), json_encode(array_count_values(array_column($p['entries'], 'entry_type'))));
        $o[] = '   Debts: '.implode(', ', array_map(fn ($d) => $d['def']['name'].($d['create'] ? ' (new)' : " (existing #{$d['id']})"), $p['debts']));
        $newCats = array_filter($p['categories'], fn ($c) => $c['create']);
        $o[] = '   Categories to create on this profile: '.($newCats ? implode(', ', array_column($newCats, 'name_ar')) : 'none');
        $o[] = sprintf('   Checkpoints validated: %d cash, %d debt — %d failed',
            count($p['checks']), count($p['debtChecks']), count(array_filter(array_merge($p['checks'], $p['debtChecks']), fn ($c) => ! $c['ok'])));

        // 2. Duplicates
        $o[] = "\n2) DUPLICATE DETECTION";
        $d = array_filter($p['tx'], fn ($t) => $t['duplicates']);
        $o[] = '   Same user + type + amount + day, outside this batch: '.($d ? count($d).' match(es)' : 'none');
        foreach ($d as $t) {
            $o[] = "     {$t['date']} {$t['type']} {$t['amount']} ↔ existing #".implode(', #', $t['duplicates']);
        }
        $o[] = '   Existing transactions on the account inside the window: '.($p['overlap']->isEmpty() ? 'none' : $p['overlap']->count());
        foreach ($p['overlap'] as $t) {
            $o[] = "     #{$t->id} {$t->occurred_at} {$t->type->value} ".$m($t->amount_minor / 100);
        }
        $o[] = '   Rows already imported by an earlier run (will be skipped): '.($byStatus['already-imported'] ?? 0);
        $o[] = '   Corrections applied as replacements (old amount NOT imported): '.implode(', ', array_map(fn ($t) => "{$t['date']} {$t['amount']} (not {$t['corrected_from']})", array_filter($p['tx'], fn ($t) => $t['corrected_from'])));

        // 3. Monthly totals
        $o[] = "\n3) MONTHLY TOTALS (EGP)";
        $o[] = '   month     income   expense   daily*   fixed**  capital   debt-in  debt-out  adj(+/-)';
        $months = [];
        foreach ($p['tx'] as $t) {
            $k = substr($t['date'], 0, 7);
            $months[$k] ??= array_fill_keys(['income', 'expense', 'daily', 'fixed', 'capital', 'debt_in', 'debt_out', 'adj'], 0);
            $a = $t['amount'];
            if ($t['kind'] === 'regular') {
                $months[$k][$t['type']] += $a;
                if ($t['type'] === 'expense') {
                    $t['fixed'] ? $months[$k]['fixed'] += $a : ($t['capital'] ? $months[$k]['capital'] += $a : $months[$k]['daily'] += $a);
                }
            } elseif ($t['kind'] === 'debt') {
                $t['type'] === 'income' ? $months[$k]['debt_in'] += $a : $months[$k]['debt_out'] += $a;
            } else {
                $months[$k]['adj'] += $t['type'] === 'income' ? $a : -$a;
            }
        }
        foreach ($months as $k => $v) {
            $o[] = sprintf('   %s %9s %9s %8s %8s %8s %9s %9s %9s', $k, $m($v['income']), $m($v['expense']), $m($v['daily']), $m($v['fixed']), $m($v['capital']), $m($v['debt_in']), $m($v['debt_out']), ($v['adj'] >= 0 ? '+' : '').$m($v['adj']));
        }
        $o[] = '   * daily = regular expenses excluding rent/utilities/home internet and the apartment installment';
        $o[] = '   ** fixed = rent, electricity, gas, home internet (still reduce cash). Debt and adjustment rows are never income/expense.';

        // 4. Cash reconciliation
        $o[] = "\n4) CASH RECONCILIATION";
        foreach ($p['checks'] as $c) {
            $o[] = sprintf('   %s %-44s confirmed %7s  ledger %7s  %s', $c['date'], $c['label'], $m($c['expected']), $m($c['actual']), $c['ok'] ? 'OK' : 'MISMATCH');
        }
        $o[] = '   Reconciliation adjustments (the only non-transaction cash rows):';
        foreach (array_filter($p['tx'], fn ($t) => $t['kind'] === 'adjustment') as $t) {
            $o[] = sprintf('     %s %s%s — %s', $t['date'], $t['type'] === 'income' ? '+' : '-', $m($t['amount']), $t['notes']);
        }

        // 5. Debts
        $o[] = "\n5) DEBT & RECEIVABLE RECONCILIATION";
        foreach ($p['debtChecks'] as $c) {
            $o[] = sprintf('   %s %-22s confirmed %6s  ledger %6s  %s', $c['date'], $c['label'], $m($c['expected']), $m($c['actual']), $c['ok'] ? 'OK' : 'MISMATCH');
        }
        foreach ($p['debts'] as $key => $d) {
            $o[] = "   {$d['def']['name']} [{$d['def']['direction']}]";
            foreach (array_filter($p['entries'], fn ($e) => $e['debt'] === $key) as $e) {
                $o[] = sprintf('     %s %-8s %7s → %s%s', $e['date'], $e['entry_type'], ($e['amount'] >= 0 ? '+' : '').$m($e['amount']),
                    $d['def']['balance_known'] ? $m($e['balance_after']) : 'n/a', $e['tx_key'] ? ' (cash)' : ' (no cash)');
            }
        }
        $f = $p['final'];
        $o[] = sprintf('   FINAL: cash %s + receivables %s − liabilities %s = net %s EGP  (card balance unknown, excluded)', $m($f['cash']), $m($f['receivables']), $m($f['liabilities']), $m($f['net']));
        $o[] = sprintf('   Net personal debt (liabilities − receivables): %s EGP', $m($f['liabilities'] - $f['receivables']));

        // 6. Uncertain
        $o[] = "\n6) UNCERTAIN DATES / MISSING INFORMATION";
        foreach ($p['tx'] as $t) {
            if ($t['review'] || $t['span']) {
                $o[] = "   - {$t['date']} {$t['type']} {$t['amount']}: {$t['notes']}";
            }
        }
        $openings = array_map(fn ($e) => $p['debts'][$e['debt']]['def']['name'].' '.$m($e['amount']), array_filter($p['entries'], fn ($e) => $e['entry_type'] === 'opening'));
        $o[] = '   - Debt opening balances on 2026-10-01 are derived from your end-October balances minus October activity ('
            .implode(', ', $openings).'); no pre-October history was supplied. One opening per debt, no second opening liability.';
        $o[] = '   - Credit card: repayments of 630 (Oct 28) and 794 (Dec 3) are recorded; the card\'s outstanding balance is unknown and NOT assumed to be zero.';
        $o[] = '   - Home internet was paid twice in two days (Dec 10: 137, Dec 11: 377), imported as reported; please confirm both are real.';
        $o[] = '   - Times of day are synthetic (10:00 + 15 min per row) and only preserve the reported order; dates are as reported.';
        $o[] = '   - Savings targets (14000 → 12000 → 18500 → cancelled) are planning records, not imported as transactions.';

        // 7. Undo
        $o[] = "\n7) UNDO";
        $o[] = "   php artisan qershen:import-history {$this->argument('file')} --user={$p['user']->id} --rollback";
        $o[] = "   Removes only rows with import_batch = {$p['batch']} (transactions, debt entries, debts created by it,";
        $o[] = '   and categories it created if unused), then recomputes balances. A DB backup is also taken before commit/rollback.';

        // Problems
        $o[] = "\nPROBLEMS: ".($p['problems'] ? "\n   - ".implode("\n   - ", $p['problems']) : 'none — safe to commit');

        return implode("\n", $o);
    }

    private function writeReport(string $name, string $text): string
    {
        $dir = $this->option('report') ?: storage_path('app/imports');
        File::ensureDirectoryExists($dir);
        File::put($path = $dir.DIRECTORY_SEPARATOR.$name, $text);

        return $path;
    }

    private function backup(string $label): ?string
    {
        $conn = config('database.default');
        $db = config("database.connections.{$conn}.database");
        if (config("database.connections.{$conn}.driver") !== 'sqlite' || ! is_file($db)) {
            return null;
        }
        $dir = storage_path('app/backups');
        File::ensureDirectoryExists($dir);
        File::copy($db, $path = $dir.DIRECTORY_SEPARATOR.'qershen-'.$label.'-'.now()->format('Ymd-His').'.sqlite');

        return $path;
    }
}
