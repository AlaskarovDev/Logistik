<?php

namespace App\Support\Barcode;

use InvalidArgumentException;

/** Code 128 as an SVG: set B for text, GS1-128 (set C) for an SSCC. */
final class Code128
{
    private const FNC1 = 102;

    private const START_B = 104;

    private const START_C = 105;

    private const STOP = 106;

    /** Bar and space widths of values 0-106. */
    private const PATTERNS = [
        '212222', '222122', '222221', '121223', '121322', '131222', '122213', '122312', '132212', '221213',
        '221312', '231212', '112232', '122132', '122231', '113222', '123122', '123221', '223211', '221132',
        '221231', '213212', '223112', '312131', '311222', '321122', '321221', '312212', '322112', '322211',
        '212123', '212321', '232121', '111323', '131123', '131321', '112313', '132113', '132311', '211313',
        '231113', '231311', '112133', '112331', '132131', '113123', '113321', '133121', '313121', '211331',
        '231131', '213113', '213311', '213131', '311123', '311321', '331121', '312113', '312311', '332111',
        '314111', '221411', '431111', '111224', '111422', '121124', '121421', '141122', '141221', '112214',
        '112412', '122114', '122411', '142112', '142211', '241211', '221114', '413111', '241112', '134111',
        '111242', '121142', '121241', '114212', '124112', '124211', '411212', '421112', '421211', '212141',
        '214121', '412121', '111143', '111341', '131141', '114113', '114311', '411113', '411311', '113141',
        '114131', '311141', '411131', '211412', '211214', '211232', '2331112',
    ];

    public static function text(string $text): string
    {
        if (preg_match('/^[\x20-\x7E]{1,60}$/', $text) !== 1) {
            throw new InvalidArgumentException('Code 128 B: 1-60 printable ASCII characters expected.');
        }

        return self::svg([self::START_B, ...array_map(fn (string $c) => ord($c) - 32, str_split($text))]);
    }

    /** GS1-128 with application identifier (00). */
    public static function sscc(string $sscc): string
    {
        if (preg_match('/^\d{18}$/', $sscc) !== 1) {
            throw new InvalidArgumentException('An SSCC has 18 digits.');
        }

        return self::svg([self::START_C, self::FNC1, ...array_map('intval', str_split('00'.$sscc, 2))]);
    }

    /** @param  list<int>  $codes  start code and data, without checksum and stop */
    private static function svg(array $codes): string
    {
        $sum = $codes[0];
        foreach (array_slice($codes, 1) as $i => $code) {
            $sum += ($i + 1) * $code;
        }
        $x = 10; // quiet zone
        $bars = '';
        foreach ([...$codes, $sum % 103, self::STOP] as $code) {
            foreach (str_split(self::PATTERNS[$code]) as $i => $width) {
                if ($i % 2 === 0) {
                    $bars .= "M{$x} 0h{$width}v60h-{$width}z";
                }
                $x += (int) $width;
            }
        }
        $total = $x + 10;

        return "<svg xmlns=\"http://www.w3.org/2000/svg\" viewBox=\"0 0 {$total} 60\" preserveAspectRatio=\"none\" shape-rendering=\"crispEdges\"><rect width=\"{$total}\" height=\"60\" fill=\"#fff\"/><path d=\"{$bars}\" fill=\"#000\"/></svg>";
    }
}
