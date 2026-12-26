<?php

namespace App\Services\Ai;

final readonly class AiResult
{
    /** @param array<string, mixed> $content */
    public function __construct(
        public array $content,
        public int $tokensUsed = 0,
    ) {}
}
