<?php

namespace App\Services\Ai;

/**
 * Provider-agnostic contract. Implement this for any LLM vendor and bind it in
 * AppServiceProvider under the name you set in AI_DRIVER. Providers receive only
 * aggregated, anonymised numbers / short notes — never tokens, emails or phones.
 */
interface AiProvider
{
    public function name(): string;

    /**
     * @param  array<string, mixed>  $stats  Aggregated weekly figures (see AiService::weeklyStats)
     * @return AiResult content: { headline: string, insights: list<string>, tip: string }
     */
    public function weeklySummary(array $stats): AiResult;

    /**
     * @param  list<array{id:int, name_ar:string, name_en:?string}>  $categories
     * @return AiResult content: { category_id: ?int, confidence: float }
     */
    public function suggestCategory(string $text, string $type, array $categories): AiResult;
}
