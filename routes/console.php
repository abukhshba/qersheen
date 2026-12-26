<?php

use App\Enums\Plan;
use App\Enums\SubscriptionStatus;
use App\Jobs\WarmWeeklySummary;
use App\Models\Subscription;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('subscriptions:expire', function () {
    $count = Subscription::query()->where('status', SubscriptionStatus::Active)
        ->where(fn ($q) => $q
            ->where(fn ($q) => $q->where('plan', Plan::Trial)->where('trial_ends_at', '<=', now()))
            ->orWhere(fn ($q) => $q->where('plan', Plan::Pro)->whereNotNull('ends_at')->where('ends_at', '<=', now())))
        ->update(['status' => SubscriptionStatus::Expired]);

    $this->info("Expired {$count} subscription(s).");
})->purpose('Mark lapsed trials / Pro subscriptions as expired');

Artisan::command('ai:warm-summaries', function () {
    Subscription::query()->where('status', SubscriptionStatus::Active)->whereIn('plan', [Plan::Trial, Plan::Pro])
        ->pluck('user_id')->unique()->each(fn ($id) => WarmWeeklySummary::dispatch($id));
})->purpose('Queue weekly AI summaries for users with Pro access');

Schedule::command('subscriptions:expire')->hourly();
Schedule::command('ai:warm-summaries')->weeklyOn(6, '08:00')->timezone('Africa/Cairo'); // Saturday morning
