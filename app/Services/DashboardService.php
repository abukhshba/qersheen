<?php

namespace App\Services;

use App\Enums\TransactionType;
use App\Models\Transaction;
use App\Models\User;
use App\Support\Month;
use Carbon\CarbonImmutable;

class DashboardService
{
    /** range => [days in window, days per bar] */
    public const EXPENSE_RANGES = ['7d' => [7, 1], '30d' => [30, 1], '90d' => [91, 7]];

    /**
     * Living expenses for a rolling window ending today (user's timezone), in daily bars, or weekly
     * bars for 3 months (13 rolling weeks, the last one ending today). Also returns the window just
     * before it for comparison. Debt legs and adjustments are excluded.
     *
     * @return array<string, mixed>
     */
    public function expenses(User $user, string $range = '7d'): array
    {
        [$days, $per] = self::EXPENSE_RANGES[$range];
        $tz = $user->timezone ?: config('app.timezone');
        $today = CarbonImmutable::now($tz)->startOfDay();
        $from = $today->subDays($days - 1);
        $prevFrom = $from->subDays($days);

        $rows = Transaction::query()
            ->where('user_id', $user->id)
            ->regular()
            ->where('type', TransactionType::Expense->value)
            ->between($prevFrom, $today->addDay())
            ->get(['amount_minor', 'occurred_at']);

        $byDay = [];
        $previous = 0;
        foreach ($rows as $t) {
            $at = CarbonImmutable::parse($t->occurred_at)->setTimezone($tz);
            if ($at->lt($from)) {
                $previous += $t->amount_minor;
                continue;
            }
            $key = $at->toDateString();
            $byDay[$key] ??= ['total' => 0, 'count' => 0];
            $byDay[$key]['total'] += $t->amount_minor;
            $byDay[$key]['count']++;
        }

        $points = [];
        for ($start = $from; $start->lte($today); $start = $start->addDays($per)) {
            $end = $start->addDays($per - 1);
            $point = ['start' => $start->toDateString(), 'end' => $end->toDateString(), 'total_minor' => 0, 'count' => 0];
            for ($d = $start; $d->lte($end); $d = $d->addDay()) {
                $point['total_minor'] += $byDay[$d->toDateString()]['total'] ?? 0;
                $point['count'] += $byDay[$d->toDateString()]['count'] ?? 0;
            }
            $points[] = $point;
        }
        $total = array_sum(array_column($points, 'total_minor'));

        return [
            'range' => $range,
            'bucket' => $per === 1 ? 'day' : 'week',
            'points' => $points,
            'total_minor' => $total,
            'average_minor' => intdiv($total, count($points)),  // per bar: the reference line
            'daily_average_minor' => intdiv($total, $days),      // per day: comparable across ranges
            'max_minor' => max(array_column($points, 'total_minor')),
            'previous_total_minor' => $previous,
            'change_percent' => $previous > 0 ? round((($total - $previous) / $previous) * 100, 1) : null,
        ];
    }

    /** @return array<string, mixed> */
    public function summary(User $user, ?string $month): array
    {
        [$from, $to] = Month::range($month, $user->timezone);

        $totals = Transaction::query()
            ->where('user_id', $user->id)
            ->regular()
            ->between($from, $to)
            ->selectRaw('type, SUM(amount_minor) AS total, COUNT(*) AS cnt')
            ->groupBy('type')
            ->get()
            ->keyBy(fn ($r) => $r->type instanceof TransactionType ? $r->type->value : $r->type);

        $income = (int) ($totals['income']->total ?? 0);
        $expense = (int) ($totals['expense']->total ?? 0);
        $net = $income - $expense;

        $top = Transaction::query()
            ->where('transactions.user_id', $user->id)
            ->where('transactions.type', TransactionType::Expense->value)
            ->regular()
            ->between($from, $to)
            ->leftJoin('categories', 'categories.id', '=', 'transactions.category_id')
            ->selectRaw('transactions.category_id, categories.name_ar, categories.icon, categories.color, SUM(transactions.amount_minor) AS total')
            ->groupBy('transactions.category_id', 'categories.name_ar', 'categories.icon', 'categories.color')
            ->orderByDesc('total')
            ->limit(5)
            ->get()
            ->map(fn ($r) => [
                'category_id' => $r->category_id,
                'name_ar' => $r->name_ar ?? 'بدون فئة',
                'icon' => $r->icon ?? 'help-circle',
                'color' => $r->color ?? '#94A3B8',
                'total_minor' => (int) $r->total,
                'percent' => $expense > 0 ? round(((int) $r->total / $expense) * 100, 1) : 0.0,
            ])->values();

        $recent = Transaction::query()
            ->where('user_id', $user->id)
            ->with(['category', 'account'])
            ->latest('occurred_at')
            ->latest('id')
            ->limit(5)
            ->get();

        return [
            'month' => $from->format('Y-m'),
            'currency' => $user->currency,
            'total_income_minor' => $income,
            'total_expense_minor' => $expense,
            'net_minor' => $net,
            'is_surplus' => $net >= 0,
            'savings_rate' => $income > 0 ? round(($net / $income) * 100, 1) : 0.0,
            'transactions_count' => (int) (($totals['income']->cnt ?? 0) + ($totals['expense']->cnt ?? 0)),
            'top_categories' => $top,
            'recent_transactions' => \App\Http\Resources\TransactionResource::collection($recent)->resolve(request()),
            'total_balance_minor' => (int) $user->accounts()->sum('balance_minor'),
        ];
    }
}
