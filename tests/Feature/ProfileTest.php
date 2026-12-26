<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class ProfileTest extends TestCase
{
    use RefreshDatabase;

    private function user(array $attrs = []): User
    {
        return User::factory()->create(['email' => 'me@example.com', 'phone' => '01012345678', 'password' => 'old-pass-123'] + $attrs);
    }

    public function test_profile_can_be_updated_with_normalised_identity_and_gender(): void
    {
        $this->actingAs($this->user(), 'sanctum');

        $this->putJson('/api/v1/auth/me', ['name' => 'محمود', 'email' => 'New@Example.COM', 'phone' => '+20 111 222 3333', 'gender' => 'male'])
            ->assertOk()
            ->assertJsonPath('data.user.email', 'new@example.com')
            ->assertJsonPath('data.user.phone', '01112223333')
            ->assertJsonPath('data.user.gender', 'male');

        $this->getJson('/api/v1/auth/me')->assertJsonPath('data.user.gender', 'male');

        // Keeping your own email/phone is fine; gender can be cleared; only male/female accepted.
        $this->putJson('/api/v1/auth/me', ['name' => 'محمود', 'email' => 'new@example.com', 'phone' => '01112223333', 'gender' => null])
            ->assertOk()->assertJsonPath('data.user.gender', null);
        $this->putJson('/api/v1/auth/me', ['name' => 'x', 'email' => 'new@example.com', 'gender' => 'other'])
            ->assertStatus(422)->assertJsonValidationErrors('gender');
    }

    public function test_profile_cannot_take_another_users_email_or_phone(): void
    {
        User::factory()->create(['email' => 'taken@example.com', 'phone' => '01099999999']);
        $this->actingAs($this->user(), 'sanctum');

        $this->putJson('/api/v1/auth/me', ['name' => 'x', 'email' => 'TAKEN@example.com'])
            ->assertStatus(422)->assertJsonValidationErrors('email');
        $this->putJson('/api/v1/auth/me', ['name' => 'x', 'email' => 'me@example.com', 'phone' => '0020 109 999 9999'])
            ->assertStatus(422)->assertJsonValidationErrors('phone');
    }

    public function test_password_change_checks_current_and_signs_out_other_devices(): void
    {
        $user = $this->user();
        $phoneToken = $user->createToken('phone')->plainTextToken;
        $user->createToken('tablet');
        $auth = ['Authorization' => "Bearer {$phoneToken}"];

        $this->putJson('/api/v1/auth/password', ['current_password' => 'wrong', 'password' => 'new-pass-456', 'password_confirmation' => 'new-pass-456'], $auth)
            ->assertStatus(422)->assertJsonValidationErrors('current_password');
        $this->putJson('/api/v1/auth/password', ['current_password' => 'old-pass-123', 'password' => 'new-pass-456', 'password_confirmation' => 'nope'], $auth)
            ->assertStatus(422)->assertJsonValidationErrors('password');
        $this->putJson('/api/v1/auth/password', ['current_password' => 'old-pass-123', 'password' => 'old-pass-123', 'password_confirmation' => 'old-pass-123'], $auth)
            ->assertStatus(422)->assertJsonValidationErrors('password');

        $this->putJson('/api/v1/auth/password', ['current_password' => 'old-pass-123', 'password' => 'new-pass-456', 'password_confirmation' => 'new-pass-456'], $auth)
            ->assertOk();

        $this->assertTrue(Hash::check('new-pass-456', $user->fresh()->password));
        $this->assertSame(['phone'], $user->tokens()->pluck('name')->all()); // tablet signed out, this phone kept
        $this->postJson('/api/v1/auth/login', ['login' => 'me@example.com', 'password' => 'new-pass-456'])->assertOk();
        $this->postJson('/api/v1/auth/login', ['login' => 'me@example.com', 'password' => 'old-pass-123'])->assertStatus(401);
    }
}
