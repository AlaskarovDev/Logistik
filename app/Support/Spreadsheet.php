<?php

namespace App\Support;

final class Spreadsheet
{
    /** Neutralise spreadsheet formulas (CSV/XLSX injection) in user-controlled text. */
    public static function safe(mixed $value): mixed
    {
        return is_string($value) && $value !== '' && in_array($value[0], ['=', '+', '-', '@', "\t", "\r"], true)
            ? "'".$value
            : $value;
    }
}
