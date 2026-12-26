<?php

namespace App\Support;

use Carbon\CarbonImmutable;

/** Helpers for "YYYY-MM" month strings resolved in the user's timezone. */
final class Month
{
    /** @return array{0: CarbonImmutable, 1: CarbonImmutable} [start, endExclusive] */
    public static function range(?string $month, string $timezone = 'Africa/Cairo'): array
    {
        $start = self::start($month, $timezone);

        return [$start, $start->addMonth()];
    }

    public static function start(?string $month, string $timezone = 'Africa/Cairo'): CarbonImmutable
    {
        return $month
            ? CarbonImmutable::createFromFormat('!Y-m', $month, $timezone)->startOfMonth()
            : CarbonImmutable::now($timezone)->startOfMonth();
    }

    public static function current(string $timezone = 'Africa/Cairo'): string
    {
        return CarbonImmutable::now($timezone)->format('Y-m');
    }
}
