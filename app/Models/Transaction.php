<?php

namespace App\Models;

use App\Enums\TransactionKind;
use App\Enums\TransactionType;
use App\Observers\TransactionObserver;
use Illuminate\Database\Eloquent\Attributes\ObservedBy;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;

#[ObservedBy(TransactionObserver::class)]
class Transaction extends Model
{
    use SoftDeletes;

    protected $fillable = [
        'user_id', 'account_id', 'category_id', 'type', 'kind', 'amount_minor', 'notes', 'occurred_at', 'client_uuid', 'import_batch',
    ];

    /** New rows from the app are ordinary living income/expense. */
    protected $attributes = ['kind' => 'regular'];

    protected function casts(): array
    {
        return [
            'type' => TransactionType::class,
            'kind' => TransactionKind::class,
            'amount_minor' => 'integer',
            'occurred_at' => 'datetime',
        ];
    }

    public function scopeBetween(Builder $query, $from, $to): Builder
    {
        return $query->where('occurred_at', '>=', $from)->where('occurred_at', '<', $to);
    }

    /** Only living income/expense: excludes debt cash legs and reconciliation adjustments. */
    public function scopeRegular(Builder $query): Builder
    {
        return $query->where($query->qualifyColumn('kind'), TransactionKind::Regular->value);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function account(): BelongsTo
    {
        return $this->belongsTo(Account::class);
    }

    public function category(): BelongsTo
    {
        return $this->belongsTo(Category::class);
    }
}
