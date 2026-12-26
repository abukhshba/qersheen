<?php

namespace Tests\Feature;

use App\Models\Transaction;
use App\Models\User;
use Database\Seeders\CategorySeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class DebtRecordingTest extends TestCase
{
    use RefreshDatabase;

    private User $user;
    private int $cashId;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(CategorySeeder::class);
        $this->postJson('/api/v1/auth/register', [
            'name' => 'منى', 'email' => 'mona@example.com', 'password' => 'secret123', 'password_confirmation' => 'secret123',
        ])->assertCreated();
        $this->user = User::where('email', 'mona@example.com')->first();
        $this->cashId = $this->user->accounts()->first()->id;
        Sanctum::actingAs($this->user);
    }

    private function entry(int $debtId, string $type, int $minor, array $extra = [])
    {
        return $this->postJson("/api/v1/debts/{$debtId}/entries", $extra + [
            'client_uuid' => (string) Str::uuid(), 'entry_type' => $type, 'amount_minor' => $minor,
            'account_id' => $this->cashId, 'occurred_at' => now()->toIso8601String(),
        ]);
    }

    private function cash(): int
    {
        return (int) $this->user->accounts()->first()->fresh()->balance_minor;
    }

    public function test_borrow_and_repay_move_cash_and_debt_together(): void
    {
        $debt = $this->postJson('/api/v1/debts', ['name' => 'أخويا', 'direction' => 'payable', 'opening_balance_minor' => 300000])
            ->assertCreated()->assertJsonPath('data.balance_minor', 300000)->json('data');
        $this->assertSame(0, $this->cash()); // an old balance moves no cash now

        $this->entry($debt['id'], 'borrow', 100000)->assertCreated()->assertJsonPath('data.balance_minor', 400000);
        $this->assertSame(100000, $this->cash());

        $this->entry($debt['id'], 'repay', 70000, ['notes' => 'جزء من الدين'])->assertCreated()->assertJsonPath('data.balance_minor', 330000);
        $this->assertSame(30000, $this->cash());

        $this->entry($debt['id'], 'charge', 175000, ['account_id' => null])->assertCreated()->assertJsonPath('data.balance_minor', 505000);
        $this->assertSame(30000, $this->cash()); // installment added: no cash

        // Cash legs are debt-kind: never counted as income/expense on the dashboard.
        $this->getJson('/api/v1/dashboard/summary')->assertOk()
            ->assertJsonPath('data.total_income_minor', 0)->assertJsonPath('data.total_expense_minor', 0)
            ->assertJsonPath('data.total_balance_minor', 30000);
        $this->getJson('/api/v1/debts')->assertJsonPath('data.totals.liabilities_minor', 505000);
    }

    public function test_lend_and_collect_on_a_receivable(): void
    {
        $this->user->accounts()->first()->forceFill(['opening_balance_minor' => 500000])->save();
        \App\Models\Account::recalculate($this->cashId);
        $debt = $this->postJson('/api/v1/debts', ['name' => 'زميلي', 'direction' => 'receivable'])->assertCreated()->json('data');

        $this->entry($debt['id'], 'lend', 200000)->assertCreated()->assertJsonPath('data.balance_minor', 200000);
        $this->assertSame(300000, $this->cash());
        $this->entry($debt['id'], 'collect', 150000)->assertCreated()->assertJsonPath('data.balance_minor', 50000);
        $this->assertSame(450000, $this->cash());
    }

    public function test_rules_overpay_wrong_type_missing_account_duplicate_name(): void
    {
        $debt = $this->postJson('/api/v1/debts', ['name' => 'زوجتي', 'direction' => 'payable', 'opening_balance_minor' => 50000])->json('data');

        $this->entry($debt['id'], 'repay', 60000)->assertStatus(422)->assertJsonValidationErrors('amount_minor');
        $this->entry($debt['id'], 'lend', 1000)->assertStatus(422)->assertJsonValidationErrors('entry_type');
        $this->entry($debt['id'], 'repay', 1000, ['account_id' => null])->assertStatus(422)->assertJsonValidationErrors('account_id');
        $this->postJson('/api/v1/debts', ['name' => ' زوجتي ', 'direction' => 'payable'])->assertStatus(422)->assertJsonValidationErrors('name');
        $this->assertSame(0, $this->cash());
    }

    public function test_replayed_request_is_not_recorded_twice(): void
    {
        $debt = $this->postJson('/api/v1/debts', ['name' => 'أخويا', 'direction' => 'payable'])->json('data');
        $uuid = (string) Str::uuid();

        $this->entry($debt['id'], 'borrow', 100000, ['client_uuid' => $uuid])->assertCreated();
        $this->entry($debt['id'], 'borrow', 100000, ['client_uuid' => $uuid])->assertOk()->assertJsonPath('data.balance_minor', 100000);
        $this->assertSame(100000, $this->cash());
    }

    public function test_deleting_an_entry_undoes_cash_and_debt(): void
    {
        $debt = $this->postJson('/api/v1/debts', ['name' => 'أخويا', 'direction' => 'payable'])->json('data');
        $after = $this->entry($debt['id'], 'borrow', 100000)->json('data');

        $this->deleteJson("/api/v1/debts/{$debt['id']}/entries/{$after['entries'][0]['id']}")->assertOk()->assertJsonPath('data.balance_minor', 0);
        $this->assertSame(0, $this->cash());
    }

    public function test_debt_cash_rows_cannot_be_edited_from_transactions_or_sync(): void
    {
        $debt = $this->postJson('/api/v1/debts', ['name' => 'أخويا', 'direction' => 'payable'])->json('data');
        $this->entry($debt['id'], 'borrow', 100000);
        $tx = Transaction::where('user_id', $this->user->id)->firstOrFail();
        $this->assertSame('debt', $tx->kind->value);

        $this->putJson("/api/v1/transactions/{$tx->id}", ['amount_minor' => 5])->assertStatus(422)->assertJsonPath('error_code', 'transaction_locked');
        $this->deleteJson("/api/v1/transactions/{$tx->id}")->assertStatus(422);
        $this->postJson('/api/v1/transactions/sync', ['changes' => [[
            'client_uuid' => $tx->client_uuid, 'account_id' => $this->cashId, 'type' => 'expense', 'amount_minor' => 5,
            'occurred_at' => now()->toIso8601String(), 'updated_at' => now()->addMinute()->toIso8601String(),
        ]], 'last_synced_at' => null])->assertOk()->assertJsonCount(1, 'data.rejected');

        $this->assertSame(100000, $tx->fresh()->amount_minor);
        $this->assertSame(100000, $this->cash());
    }

    public function test_daily_expenses_cover_last_7_days_and_only_living_expenses(): void
    {
        $this->travelTo(\Carbon\CarbonImmutable::parse('2026-12-25 15:00', 'Africa/Cairo'));
        $cat = \App\Models\Category::whereNull('user_id')->where('name_en', 'Other Expense')->value('id');
        $add = fn (string $at, int $minor, string $type = 'expense', string $kind = 'regular') => Transaction::create([
            'user_id' => $this->user->id, 'account_id' => $this->cashId, 'category_id' => $type === 'expense' ? $cat : null,
            'type' => $type, 'kind' => $kind, 'amount_minor' => $minor, 'occurred_at' => $at, 'client_uuid' => (string) Str::uuid(),
        ]);
        $add('2026-12-25 09:00', 41500);
        $add('2026-12-25 23:59', 500);
        $add('2026-12-19 00:00', 20500);          // first day of the window
        $add('2026-12-18 23:59', 51000);          // previous window
        $add('2026-12-24 10:00', 99999, 'income'); // income: ignored
        $add('2026-12-24 11:00', 77777, 'expense', 'debt'); // debt repayment: not a living expense

        $res = $this->getJson('/api/v1/dashboard/expenses')->assertOk()->json('data'); // default 7d

        $this->assertSame('day', $res['bucket']);
        $this->assertSame(['2026-12-19', '2026-12-20', '2026-12-21', '2026-12-22', '2026-12-23', '2026-12-24', '2026-12-25'], array_column($res['points'], 'start'));
        $this->assertSame([20500, 0, 0, 0, 0, 0, 42000], array_column($res['points'], 'total_minor'));
        $this->assertSame(2, $res['points'][6]['count']);
        $this->assertSame(62500, $res['total_minor']);
        $this->assertSame(8928, $res['average_minor']);
        $this->assertSame(8928, $res['daily_average_minor']);
        $this->assertSame(51000, $res['previous_total_minor']);
        $this->assertSame(22.5, $res['change_percent']);

        // Last month: 30 daily bars, Nov 26 → Dec 25.
        $month = $this->getJson('/api/v1/dashboard/expenses?range=30d')->assertOk()->json('data');
        $this->assertCount(30, $month['points']);
        $this->assertSame(['2026-11-26', '2026-12-25'], [$month['points'][0]['start'], $month['points'][29]['end']]);
        $this->assertSame(113500, $month['total_minor']);
        $this->assertSame(0, $month['previous_total_minor']);
        $this->assertNull($month['change_percent']);

        // 3 months: 13 rolling weeks, the last one Dec 19 → 25 (today).
        $q = $this->getJson('/api/v1/dashboard/expenses?range=90d')->assertOk()->json('data');
        $this->assertSame('week', $q['bucket']);
        $this->assertCount(13, $q['points']);
        $this->assertSame(['2026-12-19', '2026-12-25'], [$q['points'][12]['start'], $q['points'][12]['end']]);
        $this->assertSame(['2026-12-12', '2026-12-18'], [$q['points'][11]['start'], $q['points'][11]['end']]);
        $this->assertSame([51000, 62500], [$q['points'][11]['total_minor'], $q['points'][12]['total_minor']]);
        $this->assertSame(113500, $q['total_minor']);
        $this->assertSame(intdiv(113500, 13), $q['average_minor']);
        $this->assertSame(intdiv(113500, 91), $q['daily_average_minor']);

        $this->getJson('/api/v1/dashboard/expenses?range=1y')->assertStatus(422);
    }

    public function test_other_users_debts_are_out_of_reach(): void
    {
        $debt = $this->postJson('/api/v1/debts', ['name' => 'أخويا', 'direction' => 'payable'])->json('data');
        $other = User::factory()->create();
        Sanctum::actingAs($other);
        $this->entry($debt['id'], 'charge', 1000, ['account_id' => null])->assertNotFound();
    }
}
