<?php

namespace App\Services;

use App\Enums\TransactionType;
use App\Models\Budget;
use App\Models\Transaction;
use App\Models\User;
use App\Support\Month;
use Illuminate\Support\Collection;

class BudgetService
{
    /**
     * Attach spent_minor to each budget with two aggregate queries (no N+1).
     *
     * @param  Collection<int, Budget>  $budgets
     * @return Collection<int, Budget>
     */
    public function withSpending(User $user, Collection $budgets): Collection
    {
        foreach ($budgets->groupBy('month') as $month => $group) {
            [$from, $to] = Month::range($month, $user->timezone);

            $base = Transaction::query()
                ->where('user_id', $user->id)
                ->where('type', TransactionType::Expense->value)
                ->regular()
                ->between($from, $to);

            $byCategory = (clone $base)->selectRaw('category_id, SUM(amount_minor) AS total')
                ->groupBy('category_id')->pluck('total', 'category_id');
            $overall = (int) (clone $base)->sum('amount_minor');

            foreach ($group as $budget) {
                $budget->spent_minor = $budget->category_id === null
                    ? $overall
                    : (int) ($byCategory[$budget->category_id] ?? 0);
            }
        }

        return $budgets;
    }
}
