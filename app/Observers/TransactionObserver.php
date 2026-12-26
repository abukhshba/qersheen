<?php

namespace App\Observers;

use App\Models\Account;
use App\Models\Transaction;

/**
 * Keeps accounts.balance_minor in step with transactions for single-row CRUD.
 * Batch sync disables model events and recalculates affected accounts once at the end.
 */
class TransactionObserver
{
    public function saved(Transaction $transaction): void
    {
        Account::recalculate($transaction->account_id, (int) $transaction->getOriginal('account_id'));
    }

    public function deleted(Transaction $transaction): void
    {
        Account::recalculate($transaction->account_id);
    }

    public function restored(Transaction $transaction): void
    {
        Account::recalculate($transaction->account_id);
    }
}
