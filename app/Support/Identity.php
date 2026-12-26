<?php

namespace App\Support;

/**
 * Canonical forms for login identifiers, so one person can never end up with two accounts
 * because the same email/phone was typed differently. The users table also has unique
 * indexes on both columns as the last line of defence.
 */
final class Identity
{
    public static function email(?string $email): ?string
    {
        $email = mb_strtolower(trim((string) $email));

        return $email === '' ? null : $email;
    }

    /** "+20 101-234-5678", "00201012345678", "٠١٠١٢٣٤٥٦٧٨" → "01012345678". Empty → null. */
    public static function phone(?string $phone): ?string
    {
        $phone = strtr((string) $phone, [
            '٠' => '0', '١' => '1', '٢' => '2', '٣' => '3', '٤' => '4', '٥' => '5', '٦' => '6', '٧' => '7', '٨' => '8', '٩' => '9',
            '۰' => '0', '۱' => '1', '۲' => '2', '۳' => '3', '۴' => '4', '۵' => '5', '۶' => '6', '۷' => '7', '۸' => '8', '۹' => '9',
        ]);
        $digits = preg_replace('/\D+/', '', $phone);
        if (str_starts_with($digits, '0020')) {
            $digits = substr($digits, 4);
        } elseif (str_starts_with($digits, '20') && strlen($digits) === 12) {
            $digits = substr($digits, 2);
        }
        if (strlen($digits) === 10 && str_starts_with($digits, '1')) {
            $digits = '0'.$digits;
        }

        return $digits === '' ? null : $digits;
    }
}
