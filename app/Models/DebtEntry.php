<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class DebtEntry extends Model
{
    protected $fillable = [
        'debt_id', 'user_id', 'transaction_id', 'entry_type', 'amount_minor', 'occurred_at', 'notes', 'client_uuid', 'import_batch',
    ];

    protected function casts(): array
    {
        return ['amount_minor' => 'integer', 'occurred_at' => 'datetime'];
    }

    public function debt(): BelongsTo
    {
        return $this->belongsTo(Debt::class);
    }

    public function transaction(): BelongsTo
    {
        return $this->belongsTo(Transaction::class);
    }
}
