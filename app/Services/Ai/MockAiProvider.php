<?php

namespace App\Services\Ai;

/**
 * Deterministic, offline provider: Egyptian-Arabic keyword rules + templated insights.
 * Good enough for development, demos and as a fallback when a real provider is down.
 */
class MockAiProvider implements AiProvider
{
    /** keyword fragments => category name_en (matches seeded system categories) */
    private const RULES = [
        'Rent' => ['ايجار', 'إيجار', 'سكن', 'شقة'],
        'Utilities' => ['كهرب', 'ميه', 'مياه', 'غاز', 'فاتورة', 'عداد'],
        'Groceries' => ['بقال', 'خضار', 'فاكهة', 'سوبر', 'كارفور', 'هايبر', 'لحم', 'فراخ', 'عيش'],
        'Transport' => ['بنزين', 'اوبر', 'أوبر', 'كريم', 'مترو', 'ميكروباص', 'تاكسي', 'سولار', 'مواصلات', 'توك'],
        'Installments & Gameya' => ['قسط', 'أقساط', 'اقساط', 'جمعية', 'جمعيه', 'فاليو', 'تقسيط'],
        'Health' => ['دكتور', 'صيدلية', 'دوا', 'دواء', 'تحليل', 'اشعة', 'مستشفى', 'كشف'],
        'Food & Cafes' => ['مطعم', 'كافيه', 'قهوة', 'قهوه', 'طلبات', 'دليفري', 'كشري', 'فول', 'بيتزا'],
        'Mobile & Internet' => ['رصيد', 'كارت', 'شحن', 'نت', 'انترنت', 'باقة', 'فودافون', 'اورنج', 'اتصالات', 'we'],
        'Education' => ['مدرسة', 'دروس', 'درس', 'جامعة', 'كورس', 'كتب'],
        'Shopping & Clothes' => ['هدوم', 'لبس', 'جزمة', 'شوز', 'ملابس'],
        'Salary' => ['مرتب', 'راتب', 'قبض'],
        'Freelance' => ['فريلانس', 'عمل حر', 'مشروع', 'عميل', 'upwork'],
        'Gifts' => ['هدية', 'عيدية', 'نقطة'],
    ];

    public function name(): string
    {
        return 'mock';
    }

    public function weeklySummary(array $stats): AiResult
    {
        $fmt = fn (int $minor) => number_format($minor / 100, 2).' ج.م';
        $income = (int) $stats['income_minor'];
        $expense = (int) $stats['expense_minor'];
        $net = $income - $expense;
        $prev = (int) ($stats['previous_expense_minor'] ?? 0);

        $insights = [];
        $insights[] = "صرفت {$fmt($expense)} الأسبوع ده، ودخلك كان {$fmt($income)}.";

        if ($prev > 0) {
            $change = round((($expense - $prev) / $prev) * 100);
            $insights[] = $change > 0
                ? "مصاريفك زادت {$change}% عن الأسبوع اللي فات."
                : 'مصاريفك قلّت '.abs($change).'% عن الأسبوع اللي فات — برافو!';
        }

        if (! empty($stats['top_categories'][0])) {
            $top = $stats['top_categories'][0];
            $insights[] = "أكبر بند صرف كان «{$top['name']}» بمبلغ {$fmt((int) $top['total_minor'])}.";
        }

        foreach ($stats['budgets_over'] ?? [] as $b) {
            $insights[] = "تخطيت ميزانية «{$b['name']}» لهذا الشهر.";
        }

        $tip = match (true) {
            $income === 0 && $expense === 0 => 'ابدأ سجّل مصاريفك يوم بيوم عشان نقدر نديك نصايح أدق.',
            $net < 0 => 'حاول تحدد سقف يومي للمصاريف المتغيرة زي الأكل برّه والمواصلات.',
            default => 'جرّب تحوّل جزء ثابت من الفائض لحساب ادخار أول ما تقبض.',
        };

        return new AiResult([
            'headline' => $net >= 0 ? 'أسبوعك المالي ماشي كويس' : 'الأسبوع ده المصاريف كانت أكتر من الدخل',
            'insights' => $insights,
            'tip' => $tip,
        ], tokensUsed: 0);
    }

    public function suggestCategory(string $text, string $type, array $categories): AiResult
    {
        $needle = mb_strtolower($text);
        $byEn = collect($categories)->keyBy(fn ($c) => $c['name_en'] ?? '');

        foreach (self::RULES as $nameEn => $keywords) {
            foreach ($keywords as $kw) {
                if (str_contains($needle, mb_strtolower($kw)) && $byEn->has($nameEn)) {
                    return new AiResult(['category_id' => $byEn[$nameEn]['id'], 'confidence' => 0.8]);
                }
            }
        }

        // Fall back to matching a category's own Arabic name in the text.
        foreach ($categories as $c) {
            if (str_contains($needle, mb_strtolower($c['name_ar']))) {
                return new AiResult(['category_id' => $c['id'], 'confidence' => 0.6]);
            }
        }

        return new AiResult(['category_id' => null, 'confidence' => 0.0]);
    }
}
