<?php

namespace App\Services;

use App\Enums\Plan;
use App\Enums\SubscriptionStatus;
use App\Models\Subscription;
use App\Models\User;

class SubscriptionService
{
    public function startTrial(User $user): Subscription
    {
        return $user->subscriptions()->create([
            'plan' => Plan::Trial,
            'status' => SubscriptionStatus::Active,
            'trial_ends_at' => now()->addDays(config('qershen.trial_days')),
        ]);
    }

    /**
     * Current subscription, lazily expiring a lapsed trial/pro and falling back to a free plan.
     * Core tracking keeps working on "free"; only Pro/AI features are gated.
     */
    public function current(User $user): Subscription
    {
        $sub = $user->subscription()->first();

        if (! $sub) {
            return $user->subscriptions()->create(['plan' => Plan::Free, 'status' => SubscriptionStatus::Active]);
        }

        if ($sub->status === SubscriptionStatus::Active && $sub->plan !== Plan::Free && ! $sub->grantsProAccess()) {
            $sub->update(['status' => SubscriptionStatus::Expired]);
        }

        return $sub;
    }

    public function hasProAccess(User $user): bool
    {
        return $this->current($user)->grantsProAccess();
    }

    /** @return array<string, mixed> */
    public function status(User $user): array
    {
        $sub = $this->current($user);
        $trialDays = (int) config('qershen.trial_days');
        $remaining = 0;

        if ($sub->plan === Plan::Trial && $sub->trial_ends_at?->isFuture()) {
            // Round up partial days so the user sees "1 day left" until the very end.
            $remaining = (int) min($trialDays, ceil(now()->diffInSeconds($sub->trial_ends_at) / 86400));
        }

        return [
            'plan' => $sub->plan->value,
            'status' => $sub->status->value,
            'has_pro_access' => $sub->grantsProAccess(),
            'trial_days_total' => $trialDays,
            'trial_days_remaining' => $remaining,
            'trial_ends_at' => $sub->trial_ends_at?->toIso8601String(),
            'ends_at' => $sub->ends_at?->toIso8601String(),
        ];
    }
}
