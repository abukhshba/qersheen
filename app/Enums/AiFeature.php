<?php

namespace App\Enums;

enum AiFeature: string
{
    case Summary = 'summary';
    case Categorize = 'categorize';
    case Receipt = 'receipt';

    /** @return list<string> */
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}
