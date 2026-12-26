<?php

namespace App\Services\Ai;

use App\Enums\AiFeature;
use App\Enums\TransactionType;
use App\Models\Category;
use App\Models\Transaction;
use App\Models\User;
use App\Services\BudgetService;
use App\Support\Month;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;

class AiService
{
    public function __construct(
        private AiProvider $provider,
        private BudgetService $budgets,
    ) {}

    /** Cached per user per ISO week; safe to call from a queued job to pre-warm. */
    public function weeklySummary(User $user, bool $fresh = false): array
    {
        $now = CarbonImmutable::now($user->timezone);
        // Egyptian week starts Saturday.
        $weekStart = $now->startOfWeek(CarbonImmutable::SATURDAY);
        $key = "ai:summary:{$user->id}:{$weekStart->format('Y-m-d')}";

        if ($fresh) {
            Cache::forget($key);
        }

        return Cache::remember($key, now()->addMinutes(config('qershen.ai.summary_cache_minutes')), function () use ($user, $weekStart) {
            $stats = $this->weeklyStats($user, $weekStart);
            $result = $this->provider->weeklySummary($stats);
            $this->log($user, AiFeature::Summary, $result);

            return [
                'week_start' => $weekStart->toDateString(),
                'week_end' => $weekStart->addDays(6)->toDateString(),
                'stats' => $stats,
                ...$result->content,
                'generated_at' => now()->toIso8601String(),
            ];
        });
    }

    public function suggestCategory(User $user, string $text, string $type): array
    {
        $categories = Category::visibleTo($user)->where('type', $type)
            ->get(['id', 'name_ar', 'name_en'])->map->only(['id', 'name_ar', 'name_en'])->all();

        $key = 'ai:cat:'.$user->id.':'.$type.':'.md5(mb_strtolower(trim($text)));

        return Cache::remember($key, now()->addDay(), function () use ($user, $text, $type, $categories) {
            $result = $this->provider->suggestCategory($text, $type, $categories);
            $this->log($user, AiFeature::Categorize, $result);

            $category = $result->content['category_id'] ? Category::find($result->content['category_id']) : null;

            return [
                'category_id' => $category?->id,
                'category' => $category ? ['id' => $category->id, 'name_ar' => $category->name_ar, 'icon' => $category->icon, 'color' => $category->color] : null,
                'confidence' => $result->content['confidence'] ?? 0,
            ];
        });
    }

    /** @return array<string, mixed> */
    public function weeklyStats(User $user, CarbonImmutable $weekStart): array
    {
        $weekEnd = $weekStart->addWeek();
        $base = Transaction::query()->where('transactions.user_id', $user->id)->regular();

        $sum = fn ($from, $to, TransactionType $type) => (int) (clone $base)->between($from, $to)->where('type', $type->value)->sum('amount_minor');

        $top = (clone $base)->between($weekStart, $weekEnd)
            ->where('transactions.type', TransactionType::Expense->value)
            ->leftJoin('categories', 'categories.id', '=', 'transactions.category_id')
            ->selectRaw('categories.name_ar AS name, SUM(transactions.amount_minor) AS total')
            ->groupBy('categories.name_ar')->orderByDesc('total')->limit(3)->get()
            ->map(fn ($r) => ['name' => $r->name ?? 'بدون فئة', 'total_minor' => (int) $r->total])->all();

        $month = Month::current($user->timezone);
        $over = $this->budgets->withSpending($user, $user->budgets()->with('category')->where('month', $month)->get())
            ->filter(fn ($b) => $b->spent_minor > $b->limit_minor)
            ->map(fn ($b) => ['name' => $b->category?->name_ar ?? 'الميزانية العامة'])->values()->all();

        return [
            'income_minor' => $sum($weekStart, $weekEnd, TransactionType::Income),
            'expense_minor' => $sum($weekStart, $weekEnd, TransactionType::Expense),
            'previous_expense_minor' => $sum($weekStart->subWeek(), $weekStart, TransactionType::Expense),
            'top_categories' => $top,
            'budgets_over' => $over,
        ];
    }

    private function log(User $user, AiFeature $feature, AiResult $result): void
    {
        $user->aiUsageLogs()->create([
            'feature' => $feature,
            'tokens_used' => $result->tokensUsed,
            'provider' => $this->provider->name(),
        ]);
    }
}
