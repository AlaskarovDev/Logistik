<?php

namespace App\Support\Geo;

/**
 * Small, dependency-free geo helpers so zone matching works on any database
 * (no PostGIS requirement for on-prem installs). Coordinates are WGS84.
 */
final class Geo
{
    private const EARTH_RADIUS_M = 6371008.8;

    /** Great-circle distance in metres. */
    public static function distance(float $lat1, float $lng1, float $lat2, float $lng2): float
    {
        $dLat = deg2rad($lat2 - $lat1);
        $dLng = deg2rad($lng2 - $lng1);
        $a = sin($dLat / 2) ** 2 + cos(deg2rad($lat1)) * cos(deg2rad($lat2)) * sin($dLng / 2) ** 2;

        return 2 * self::EARTH_RADIUS_M * asin(min(1.0, sqrt($a)));
    }

    /**
     * Whether a GeoJSON Polygon / MultiPolygon (geometry, Feature or bare
     * ring list) contains the point. Holes are respected.
     *
     * @param  array<mixed>  $geometry
     */
    public static function geometryContains(array $geometry, float $lat, float $lng): bool
    {
        if (($geometry['type'] ?? null) === 'Feature') {
            $geometry = $geometry['geometry'] ?? [];
        }
        if (($geometry['type'] ?? null) === 'FeatureCollection') {
            foreach ($geometry['features'] ?? [] as $feature) {
                if (self::geometryContains($feature, $lat, $lng)) {
                    return true;
                }
            }

            return false;
        }

        $type = $geometry['type'] ?? 'Polygon';
        $coordinates = $geometry['coordinates'] ?? $geometry;

        $polygons = $type === 'MultiPolygon' ? $coordinates : [$coordinates];
        foreach ($polygons as $rings) {
            if (! is_array($rings) || $rings === []) {
                continue;
            }
            if (self::ringContains($rings[0], $lat, $lng)) {
                $inHole = false;
                foreach (array_slice($rings, 1) as $hole) {
                    if (self::ringContains($hole, $lat, $lng)) {
                        $inHole = true;
                        break;
                    }
                }
                if (! $inHole) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Ray casting on a ring of [lng, lat] positions (GeoJSON order).
     *
     * @param  array<int, array{0: float, 1: float}>  $ring
     */
    public static function ringContains(array $ring, float $lat, float $lng): bool
    {
        $inside = false;
        $count = count($ring);
        for ($i = 0, $j = $count - 1; $i < $count; $j = $i++) {
            [$xi, $yi] = [(float) $ring[$i][0], (float) $ring[$i][1]];
            [$xj, $yj] = [(float) $ring[$j][0], (float) $ring[$j][1]];
            if ((($yi > $lat) !== ($yj > $lat))
                && ($lng < ($xj - $xi) * ($lat - $yi) / (($yj - $yi) ?: 1e-12) + $xi)) {
                $inside = ! $inside;
            }
        }

        return $inside;
    }

    public static function isValidPoint(mixed $lat, mixed $lng): bool
    {
        return is_numeric($lat) && is_numeric($lng)
            && abs((float) $lat) <= 90 && abs((float) $lng) <= 180
            && ! ((float) $lat == 0.0 && (float) $lng == 0.0);
    }
}
