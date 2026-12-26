<?php

namespace App\Models;

use App\Enums\Plan;
use App\Enums\SubscriptionStatus;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Subscription extends Model
{
    protected $fillable = ['user_id', 'plan', 'status', 'trial_ends_at', 'ends_at', 'provider', 'provider_ref'];

    protected function casts(): array
    {
        return [
            'plan' => Plan::class,
            'status' => SubscriptionStatus::class,
            'trial_ends_at' => 'datetime',
            'ends_at' => 'datetime',
        ];
    }

    /** True when this row currently grants Pro/AI features (live trial or paid Pro). */
    public function grantsProAccess(): bool
    {
        if ($this->status !== SubscriptionStatus::Active) {
            return false;
        }

        return match ($this->plan) {
            Plan::Trial => $this->trial_ends_at?->isFuture() ?? false,
            Plan::Pro => $this->ends_at === null || $this->ends_at->isFuture(),
            Plan::Free => false,
        };
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
