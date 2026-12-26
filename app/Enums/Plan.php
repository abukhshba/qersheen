<?php

namespace App\Enums;

enum Plan: string
{
    case Free = 'free';
    case Trial = 'trial';
    case Pro = 'pro';

    /** @return list<string> */
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}
