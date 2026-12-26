<?php

namespace App\Models;

use App\Enums\AccountType;
use App\Enums\TransactionType;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Account extends Model
{
    protected $fillable = ['user_id', 'name', 'type', 'opening_balance_minor', 'balance_minor'];

    protected function casts(): array
    {
        return [
            'type' => AccountType::class,
            'opening_balance_minor' => 'integer',
            'balance_minor' => 'integer',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function transactions(): HasMany
    {
        return $this->hasMany(Transaction::class);
    }

    /** Net effect of all live (non-deleted) transactions on this account, in minor units. */
    public function transactionsNetMinor(): int
    {
        $row = $this->transactions()
            ->selectRaw('COALESCE(SUM(CASE WHEN type = ? THEN amount_minor ELSE -amount_minor END), 0) AS net', [TransactionType::Income->value])
            ->first();

        return (int) ($row->net ?? 0);
    }

    /** Recompute the cached balance from the opening balance + transactions (drift-free). */
    public function recalculateBalance(): void
    {
        $this->forceFill(['balance_minor' => $this->opening_balance_minor + $this->transactionsNetMinor()])->saveQuietly();
    }

    public static function recalculate(int ...$ids): void
    {
        static::query()->whereIn('id', array_unique(array_filter($ids)))->get()->each->recalculateBalance();
    }
}
