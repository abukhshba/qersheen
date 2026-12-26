<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** A personal liability (payable) or receivable. Its balance is always Σ of its entries. */
class Debt extends Model
{
    public const PAYABLE = 'payable';
    public const RECEIVABLE = 'receivable';

    protected $fillable = ['user_id', 'name', 'direction', 'balance_known', 'balance_minor', 'notes', 'import_batch'];

    protected function casts(): array
    {
        return ['balance_known' => 'boolean', 'balance_minor' => 'integer'];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function entries(): HasMany
    {
        return $this->hasMany(DebtEntry::class);
    }

    public function recalculateBalance(): void
    {
        $this->forceFill([
            'balance_minor' => $this->balance_known ? (int) $this->entries()->sum('amount_minor') : null,
        ])->save();
    }
}
