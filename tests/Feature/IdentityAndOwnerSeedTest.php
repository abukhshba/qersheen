<?php

namespace Tests\Feature;

use App\Models\Debt;
use App\Models\Transaction;
use App\Models\User;
use Database\Seeders\CategorySeeder;
use Database\Seeders\OwnerSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class IdentityAndOwnerSeedTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(CategorySeeder::class);
    }

    private function register(array $over = [])
    {
        return $this->postJson('/api/v1/auth/register', $over + [
            'name' => 'منى', 'email' => 'mona@example.com', 'phone' => '01112345678',
            'password' => 'secret123', 'password_confirmation' => 'secret123',
        ]);
    }

    public function test_email_cannot_be_reused_in_any_letter_case(): void
    {
        $this->register()->assertCreated();
        $this->register(['email' => '  MONA@Example.COM ', 'phone' => '01212345678'])
            ->assertStatus(422)->assertJsonPath('errors.email.0', 'الإيميل ده مسجّل قبل كده. جرّب تسجّل دخول.');
        $this->assertSame(1, User::count());
    }

    public function test_phone_cannot_be_reused_in_another_format(): void
    {
        $this->register()->assertCreated();
        foreach (['+20 111 234 5678', '00201112345678', '٠١١١٢٣٤٥٦٧٨', '011-1234-5678'] as $i => $same) {
            $this->register(['email' => "other{$i}@example.com", 'phone' => $same])
                ->assertStatus(422)->assertJsonPath('errors.phone.0', 'رقم الموبايل ده مسجّل قبل كده. جرّب تسجّل دخول.');
        }
        $this->assertSame(1, User::count());
        $this->assertDatabaseHas('users', ['phone' => '01112345678']);
    }

    public function test_arabic_digit_phone_is_stored_normalised_and_logs_in_in_any_format(): void
    {
        $this->register(['phone' => '٠١١١٢٣٤٥٦٧٨'])->assertCreated();
        $this->assertDatabaseHas('users', ['phone' => '01112345678']);
        $this->postJson('/api/v1/auth/login', ['login' => '+201112345678', 'password' => 'secret123'])->assertOk();
    }

    public function test_owner_seeder_creates_profile_imports_history_and_is_idempotent(): void
    {
        $this->requireHistoryFile();
        config(['qershen.owner' => [
            'name' => 'محمود', 'email' => 'Owner@Example.com', 'phone' => '+20 101 234 5678',
            'password_hash' => null, 'password' => 'owner-pass-123',
        ]]);

        $this->seed(OwnerSeeder::class);
        $this->seed(OwnerSeeder::class); // second run must not duplicate anything

        $owner = User::where('email', 'owner@example.com')->firstOrFail();
        $this->assertSame('01012345678', $owner->phone);
        $this->assertSame(1, User::count());
        $this->assertSame(123, Transaction::where('user_id', $owner->id)->count());
        $this->assertSame(163800, (int) $owner->accounts()->sum('balance_minor'));
        $this->assertSame(['أخويا' => 592000, 'زوجتي' => 270000, 'زميلي في الشغل' => 105500, 'بطاقة الائتمان' => null],
            Debt::where('user_id', $owner->id)->orderBy('id')->pluck('balance_minor', 'name')->all());

        $this->postJson('/api/v1/auth/login', ['login' => '01012345678', 'password' => 'owner-pass-123'])->assertOk();
        $token = $this->postJson('/api/v1/auth/login', ['login' => 'owner@example.com', 'password' => 'owner-pass-123'])->json('data.token');
        $this->withToken($token)->getJson('/api/v1/dashboard/summary?month=2026-10')->assertOk()
            ->assertJsonPath('data.total_balance_minor', 163800)
            ->assertJsonPath('data.total_income_minor', 2000000); // the opening adjustment is not income
    }

    public function test_debts_endpoint_lists_balances_totals_and_history_for_the_owner_only(): void
    {
        $this->requireHistoryFile();
        config(['qershen.owner' => ['name' => 'محمود', 'email' => 'owner@example.com', 'phone' => null, 'password_hash' => null, 'password' => 'owner-pass-123']]);
        $this->seed(OwnerSeeder::class);
        $owner = User::where('email', 'owner@example.com')->firstOrFail();

        \Laravel\Sanctum\Sanctum::actingAs($owner);
        $res = $this->getJson('/api/v1/debts')->assertOk()
            ->assertJsonPath('data.totals.liabilities_minor', 862000)
            ->assertJsonPath('data.totals.receivables_minor', 105500)
            ->assertJsonPath('data.totals.net_debt_minor', 756500)
            ->assertJsonPath('data.totals.cash_minor', 163800)
            ->assertJsonPath('data.totals.net_position_minor', -592700)
            ->assertJsonPath('data.totals.unknown_balances', 1)
            ->assertJsonCount(4, 'data.items');

        $wife = collect($res->json('data.items'))->firstWhere('name', 'زوجتي');
        $this->assertSame('payable', $wife['direction']);
        $this->assertSame(4, $wife['entries_count']);

        $detail = $this->getJson("/api/v1/debts/{$wife['id']}")->assertOk()->json('data');
        $this->assertSame(['repay', 'borrow', 'repay', 'opening'], array_column($detail['entries'], 'entry_type')); // newest first
        $this->assertSame([true, true, true, false], array_column($detail['entries'], 'moved_cash'));

        // Another user sees none of it.
        $this->register()->assertCreated();
        \Laravel\Sanctum\Sanctum::actingAs(User::where('email', 'mona@example.com')->first());
        $this->getJson('/api/v1/debts')->assertOk()->assertJsonCount(0, 'data.items');
        $this->getJson("/api/v1/debts/{$wife['id']}")->assertNotFound();
    }

    public function test_owner_seeder_keeps_an_existing_password_hash(): void
    {
        $hash = password_hash('kept-pass-1', PASSWORD_BCRYPT);
        config(['qershen.owner' => ['name' => 'محمود', 'email' => 'owner@example.com', 'phone' => null, 'password_hash' => $hash, 'password' => null]]);

        $this->seed(OwnerSeeder::class);

        $this->postJson('/api/v1/auth/login', ['login' => 'owner@example.com', 'password' => 'kept-pass-1'])->assertOk();
    }

    /** The owner's real history is kept out of git, so these checks only run where the file exists. */
    private function requireHistoryFile(): void
    {
        if (! is_file(base_path(OwnerSeeder::HISTORY_FILE))) {
            $this->markTestSkipped('Personal history file not present (it is not committed).');
        }
    }
}
