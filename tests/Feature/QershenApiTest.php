<?php

namespace Tests\Feature;

use App\Enums\Plan;
use App\Models\Category;
use App\Models\User;
use Database\Seeders\CategorySeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class QershenApiTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(CategorySeeder::class);
    }

    private function registerUser(): array
    {
        return $this->postJson('/api/v1/auth/register', [
            'name' => 'منى', 'email' => 'mona@example.com', 'phone' => '01112345678',
            'password' => 'secret123', 'password_confirmation' => 'secret123',
        ])->assertCreated()->json('data');
    }

    private function actingAsNew(): User
    {
        $this->registerUser();
        $user = User::where('email', 'mona@example.com')->first();
        Sanctum::actingAs($user);

        return $user;
    }

    public function test_register_provisions_30_day_trial_and_cash_account(): void
    {
        $data = $this->registerUser();

        $this->assertNotEmpty($data['token']);
        $this->assertSame('trial', $data['subscription']['plan']);
        $this->assertSame(30, $data['subscription']['trial_days_remaining']);
        $this->assertTrue($data['subscription']['has_pro_access']);
        $this->assertSame('EGP', $data['user']['currency']);
        $this->assertSame('Africa/Cairo', $data['user']['timezone']);
        $this->assertDatabaseHas('accounts', ['name' => 'كاش']);
    }

    public function test_login_with_phone_and_me_and_logout(): void
    {
        $this->registerUser();
        $token = $this->postJson('/api/v1/auth/login', ['login' => '01112345678', 'password' => 'secret123'])
            ->assertOk()->assertJsonPath('success', true)->json('data.token');

        $this->withToken($token)->getJson('/api/v1/auth/me')->assertOk()->assertJsonPath('data.user.email', 'mona@example.com');
        $this->withToken($token)->postJson('/api/v1/auth/logout')->assertOk();
    }

    public function test_bad_login_and_validation_use_arabic_envelope(): void
    {
        $this->postJson('/api/v1/auth/login', ['login' => 'x@y.com', 'password' => 'nope'])
            ->assertStatus(401)->assertJson(['success' => false, 'message' => 'بيانات الدخول غير صحيحة']);

        $this->postJson('/api/v1/auth/register', [])
            ->assertStatus(422)->assertJsonPath('success', false)->assertJsonPath('error_code', 'validation_failed')
            ->assertJsonPath('errors.name.0', 'حقل الاسم مطلوب.');

        $this->getJson('/api/v1/auth/me')->assertStatus(401)->assertJsonPath('error_code', 'unauthenticated');
    }

    public function test_transaction_crud_keeps_balance_in_sync(): void
    {
        $user = $this->actingAsNew();
        $account = $user->accounts()->first();
        $groceries = Category::where('name_en', 'Groceries')->first();

        $id = $this->postJson('/api/v1/transactions', [
            'account_id' => $account->id, 'category_id' => $groceries->id, 'type' => 'expense', 'amount_minor' => 12550,
        ])->assertCreated()->json('data.id');
        $this->assertSame(-12550, $account->fresh()->balance_minor);

        $this->putJson("/api/v1/transactions/{$id}", ['amount_minor' => 10000])->assertOk();
        $this->assertSame(-10000, $account->fresh()->balance_minor);

        $this->deleteJson("/api/v1/transactions/{$id}")->assertOk();
        $this->assertSame(0, $account->fresh()->balance_minor);
        $this->assertSoftDeleted('transactions', ['id' => $id]);
    }

    public function test_users_cannot_see_each_others_data(): void
    {
        $this->actingAsNew();
        $other = User::factory()->create();
        $acc = $other->accounts()->create(['name' => 'x', 'type' => 'cash']);

        $this->getJson("/api/v1/accounts/{$acc->id}")->assertNotFound();
        $this->postJson('/api/v1/transactions', ['account_id' => $acc->id, 'type' => 'expense', 'amount_minor' => 100])
            ->assertStatus(422);
    }

    public function test_sync_is_idempotent_and_handles_deletes(): void
    {
        $user = $this->actingAsNew();
        $account = $user->accounts()->first();
        $uuid = (string) Str::uuid();
        $change = [
            'client_uuid' => $uuid, 'account_id' => $account->id, 'type' => 'income', 'amount_minor' => 50000,
            'occurred_at' => now()->toIso8601String(), 'updated_at' => now()->toIso8601String(),
        ];

        $first = $this->postJson('/api/v1/transactions/sync', ['changes' => [$change, ['client_uuid' => 'bad']]])->assertOk()->json('data');
        $this->assertSame([$uuid], $first['applied']);
        $this->assertCount(1, $first['rejected']);

        // Replay: server copy is newer, so nothing changes and no duplicate is created.
        $this->postJson('/api/v1/transactions/sync', ['changes' => [$change]])->assertOk()->assertJsonPath('data.skipped.0', $uuid);
        $this->assertSame(1, $user->transactions()->count());
        $this->assertSame(50000, $account->fresh()->balance_minor);

        $this->travel(1)->minutes();
        $delete = [...$change, 'updated_at' => now()->toIso8601String(), 'deleted_at' => now()->toIso8601String()];
        $this->postJson('/api/v1/transactions/sync', ['changes' => [$delete], 'last_synced_at' => $first['server_time']])
            ->assertOk()->assertJsonPath('data.server_changes.0.client_uuid', $uuid);
        $this->assertSame(0, $user->transactions()->count());
        $this->assertSame(0, $account->fresh()->balance_minor);
    }

    public function test_dashboard_summary(): void
    {
        $user = $this->actingAsNew();
        $acc = $user->accounts()->first();
        $salary = Category::where('name_en', 'Salary')->first();
        $rent = Category::where('name_en', 'Rent')->first();
        $this->postJson('/api/v1/transactions', ['account_id' => $acc->id, 'category_id' => $salary->id, 'type' => 'income', 'amount_minor' => 1000000]);
        $this->postJson('/api/v1/transactions', ['account_id' => $acc->id, 'category_id' => $rent->id, 'type' => 'expense', 'amount_minor' => 400000]);

        $this->getJson('/api/v1/dashboard/summary?month='.now()->format('Y-m'))->assertOk()
            ->assertJsonPath('data.total_income_minor', 1000000)
            ->assertJsonPath('data.total_expense_minor', 400000)
            ->assertJsonPath('data.net_minor', 600000)
            ->assertJsonPath('data.savings_rate', 60)
            ->assertJsonPath('data.top_categories.0.name_ar', 'إيجار');
    }

    public function test_budgets_report_spending_and_reject_duplicates(): void
    {
        $user = $this->actingAsNew();
        $acc = $user->accounts()->first();
        $food = Category::where('name_en', 'Food & Cafes')->first();
        $month = now()->format('Y-m');
        $this->postJson('/api/v1/transactions', ['account_id' => $acc->id, 'category_id' => $food->id, 'type' => 'expense', 'amount_minor' => 30000]);

        $this->postJson('/api/v1/budgets', ['category_id' => $food->id, 'month' => $month, 'limit_minor' => 20000])->assertCreated()
            ->assertJsonPath('data.spent_minor', 30000)->assertJsonPath('data.is_over', true);
        $this->postJson('/api/v1/budgets', ['category_id' => $food->id, 'month' => $month, 'limit_minor' => 1])->assertStatus(422);
        $this->postJson('/api/v1/budgets', ['category_id' => null, 'month' => $month, 'limit_minor' => 100000])->assertCreated();
        $this->postJson('/api/v1/budgets', ['month' => $month, 'limit_minor' => 5])->assertStatus(422);

        $this->getJson("/api/v1/budgets?month={$month}")->assertOk()->assertJsonPath('data.meta.total', 2)
            ->assertJsonPath('data.items.0.category_id', null); // overall first
    }

    public function test_ai_available_in_trial_and_blocked_after_expiry(): void
    {
        $user = $this->actingAsNew();

        $this->getJson('/api/v1/ai/weekly-summary')->assertOk()->assertJsonStructure(['data' => ['headline', 'insights', 'tip', 'stats']]);
        $this->postJson('/api/v1/ai/suggest-category', ['text' => 'بنزين العربية'])->assertOk()
            ->assertJsonPath('data.category.name_ar', 'مواصلات وبنزين');
        $this->assertSame(2, $user->aiUsageLogs()->count());

        $this->travel(31)->days();
        $this->getJson('/api/v1/ai/weekly-summary')->assertStatus(403)->assertJsonPath('error_code', 'subscription_required');
        $this->getJson('/api/v1/subscription')->assertOk()->assertJsonPath('data.status', 'expired')
            ->assertJsonPath('data.trial_days_remaining', 0);
        // Core tracking stays available after the trial.
        $this->getJson('/api/v1/transactions')->assertOk();

        $user->subscriptions()->create(['plan' => Plan::Pro, 'status' => 'active', 'ends_at' => now()->addMonth()]);
        $this->getJson('/api/v1/ai/weekly-summary')->assertOk();
    }

    public function test_system_categories_are_read_only(): void
    {
        $this->actingAsNew();
        $sys = Category::whereNull('user_id')->first();
        $this->putJson("/api/v1/categories/{$sys->id}", ['name_ar' => 'x'])->assertForbidden();
        $this->postJson('/api/v1/categories', ['name_ar' => 'قهوة', 'type' => 'expense'])->assertCreated();
        $this->getJson('/api/v1/categories?type=expense')->assertOk()->assertJsonPath('success', true);
    }
}
