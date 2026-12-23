<?php

namespace App\Support;

/** Phone numbers as messaging providers expect them: digits with country code, no "+". */
final class Phone
{
    /**
     * Azerbaijani local forms (050 123 45 67, 50 1234567) get the 994 prefix;
     * other numbers must already carry a country code ("+" or "00").
     */
    public static function international(?string $phone): ?string
    {
        // A field may hold several numbers: use the first one.
        $first = trim(preg_split('/[,;\/]/', (string) $phone)[0]);
        $digits = preg_replace('/\D+/', '', $first);

        $number = match (true) {
            str_starts_with($first, '+') => $digits,
            str_starts_with($digits, '00') => substr($digits, 2),
            strlen($digits) === 10 && $digits[0] === '0' => '994'.substr($digits, 1),
            strlen($digits) === 9 && $digits[0] !== '0' => '994'.$digits,
            strlen($digits) === 12 && str_starts_with($digits, '994') => $digits,
            default => '',
        };
        if (str_starts_with($number, '994') && strlen($number) !== 12) {
            return null;
        }

        return preg_match('/^[1-9]\d{9,14}$/', $number) === 1 ? $number : null;
    }
}
