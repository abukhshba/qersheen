<?php

namespace App\Http\Requests\Api\V1;

class SyncTransactionsRequest extends ApiRequest
{
    public function rules(): array
    {
        return [
            'last_synced_at' => ['nullable', 'date'],
            // Items are validated one-by-one in TransactionSyncService so a single bad row can't block a batch.
            'changes' => ['present', 'array', 'max:'.config('qershen.sync.max_batch')],
            'changes.*' => ['array'],
        ];
    }
}
