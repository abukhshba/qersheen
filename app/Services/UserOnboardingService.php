<?php

namespace App\Services;

use App\Enums\AccountType;
use App\Models\User;
use Illuminate\Support\Facades\DB;

class UserOnboardingService
{
    public function __construct(private SubscriptionService $subscriptions) {}

    /** Everything a brand-new user needs to log their first expense in one tap. */
    public function provision(User $user): void
    {
        DB::transaction(function () use ($user) {
            $this->subscriptions->startTrial($user);
            $user->accounts()->create(['name' => 'كاش', 'type' => AccountType::Cash, 'opening_balance_minor' => 0, 'balance_minor' => 0]);
        });
    }
}
