<?php

namespace App\Services\Routing;

/** Google encoded polyline (precision 5), as returned by OSRM / VROOM. */
final class Polyline
{
    /** @return list<array{0: float, 1: float}> [lat, lng] pairs */
    public static function decode(string $encoded, int $precision = 5): array
    {
        $points = [];
        $index = $lat = $lng = 0;
        $length = strlen($encoded);
        $factor = 10 ** $precision;

        while ($index < $length) {
            foreach (['lat', 'lng'] as $axis) {
                $result = 0;
                $shift = 0;
                do {
                    $byte = ord($encoded[$index++]) - 63;
                    $result |= ($byte & 0x1F) << $shift;
                    $shift += 5;
                } while ($byte >= 0x20 && $index < $length);
                $delta = ($result & 1) ? ~($result >> 1) : ($result >> 1);
                $$axis += $delta;
            }
            $points[] = [round($lat / $factor, 6), round($lng / $factor, 6)];
        }

        return $points;
    }
}
