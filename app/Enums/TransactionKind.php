<?php

namespace App\Enums;

enum TransactionKind: string
{
    /** Living income or expense. The only kind counted in income/expense totals and budgets. */
    case Regular = 'regular';
    /** Cash leg of borrowing, repaying, lending or collecting. Moves cash, is not income/expense. */
    case Debt = 'debt';
    /** Documented cash reconciliation to a confirmed balance. Moves cash, is not income/expense. */
    case Adjustment = 'adjustment';

    /** @return list<string> */
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}
