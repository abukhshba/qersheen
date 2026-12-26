<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class DebtResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'direction' => $this->direction,           // payable = I owe · receivable = owed to me
            'balance_known' => $this->balance_known,
            'balance_minor' => $this->balance_minor,   // null when the full balance is not recorded
            'notes' => $this->notes,
            'entries_count' => $this->whenCounted('entries'),
            'last_activity_at' => $this->entries_max_occurred_at
                ? \Illuminate\Support\Carbon::parse($this->entries_max_occurred_at)->toIso8601String()
                : null,
            'entries' => $this->whenLoaded('entries', fn () => $this->entries->map(fn ($e) => [
                'id' => $e->id,
                'entry_type' => $e->entry_type,        // opening | borrow | repay | lend | collect | charge
                'amount_minor' => $e->amount_minor,    // signed: + increases what is outstanding
                'occurred_at' => $e->occurred_at?->toIso8601String(),
                'notes' => $e->notes,
                'moved_cash' => $e->transaction_id !== null,
            ])->values()),
        ];
    }
}
