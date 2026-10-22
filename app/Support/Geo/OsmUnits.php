<?php

namespace App\Support\Geo;

use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * Administrative units of Azerbaijani cities from OpenStreetMap (Overpass),
 * ported from the legacy portal's OsmGeo. Country-level boundaries ship as
 * static files in public/vendor/geo; city-level units (rayon, qəsəbə, kənd,
 * məhəllə) are fetched once and cached on disk for 30 days. OSM data is
 * public, so the cache is shared by all tenants.
 */
class OsmUnits
{
    public const MIRRORS = [
        'https://overpass-api.de/api/interpreter',
        'https://overpass.kumi.systems/api/interpreter',
        'https://maps.mail.ru/osm/tools/overpass/api/interpreter',
    ];

    private const TTL = 2592000; // 30 days

    /** City / district feature from the bundled country file. */
    public function city(int $osmId): ?array
    {
        // Not memoised: the decoded file is large and only needed once per request.
        $features = json_decode((string) file_get_contents(public_path('vendor/geo/az-districts.geojson')), true)['features'] ?? [];
        foreach ($features as $feature) {
            if ((int) $feature['properties']['osm_id'] === $osmId) {
                return $feature;
            }
        }

        return null;
    }

    /** Unclipped hull used for membership tests (keeps coastal units). */
    public function hull(int $osmId): ?array
    {
        $hulls = json_decode((string) file_get_contents(public_path('vendor/geo/az-city-hulls.json')), true) ?: [];

        return $hulls[(string) $osmId] ?? null;
    }

    public function cached(int $osmId, bool $allowStale = false): ?array
    {
        $path = $this->path($osmId);
        if (! is_file($path) || (! $allowStale && filemtime($path) < time() - self::TTL)) {
            return null;
        }
        $data = json_decode((string) file_get_contents($path), true);

        return is_array($data) ? $data : null;
    }

    /** Fetch from Overpass, filter to the city and cache. */
    public function fetch(int $osmId): array
    {
        $city = $this->city($osmId) ?? throw new RuntimeException('City not found');
        [$w, $s, $e, $n] = $city['properties']['bbox'];
        $bbox = sprintf('%.5f,%.5f,%.5f,%.5f', $s, $w, $n, $e);
        $places = 'city|town|suburb|quarter|neighbourhood|village|hamlet';
        $ql = '[out:json][timeout:170];('
            ."rel[\"boundary\"=\"administrative\"][\"admin_level\"~\"^(6|7|8|9|10)$\"]({$bbox});"
            ."way[\"place\"~\"^({$places})$\"]({$bbox});"
            ."rel[\"place\"~\"^({$places})$\"]({$bbox});"
            .');out geom;';

        $features = $this->toFeatures($this->overpass($ql)['elements'] ?? []);

        $cityGeom = $this->hull($osmId) ?? $city['geometry'];
        $cityArea = $this->geomArea($cityGeom);
        $selfNames = array_map(fn ($v) => mb_strtolower(trim((string) $v)), [$city['properties']['name'], $city['properties']['short'] ?? '']);

        $kept = array_values(array_filter($features, function ($f) use ($osmId, $selfNames, $cityGeom, $cityArea) {
            $p = $f['properties'];

            return (int) $p['osm_id'] !== $osmId
                && ! in_array(mb_strtolower(trim($p['name'])), $selfNames, true)
                && Geo::geometryContains($cityGeom, $p['center'][1], $p['center'][0])
                // The largest real unit (Pirallahı) is ~36 % of Baku; bigger ones are the city itself.
                && ! ($cityArea > 0 && $this->geomArea($f['geometry']) > $cityArea * 0.6);
        }));
        usort($kept, fn ($a, $b) => strcmp($a['properties']['name'], $b['properties']['name']));

        $payload = [
            'city' => ['osm_id' => $osmId, 'name' => $city['properties']['name'], 'short' => $city['properties']['short'] ?? $city['properties']['name']],
            'units' => ['type' => 'FeatureCollection', 'features' => $kept],
            'count' => count($kept),
            'fetched_at' => now()->toIso8601String(),
        ];

        $path = $this->path($osmId);
        @mkdir(dirname($path), 0775, true);
        $tmp = $path.'.'.getmypid().'.tmp';
        file_put_contents($tmp, json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        rename($tmp, $path);

        return $payload;
    }

    public function path(int $osmId): string
    {
        return storage_path("app/geo/city-{$osmId}.json");
    }

    private function overpass(string $ql): array
    {
        $last = 'unknown';
        foreach (range(1, 2) as $round) {
            foreach (self::MIRRORS as $url) {
                try {
                    // Overpass answers 406 without a User-Agent.
                    $response = Http::withUserAgent('qs-logistics/1.0 (zone module)')->accept('application/json')
                        ->connectTimeout(15)->timeout(180)->asForm()->post($url, ['data' => $ql]);
                    if ($response->ok() && is_array($json = $response->json()) && isset($json['elements'])) {
                        return $json;
                    }
                    $last = 'HTTP '.$response->status();
                } catch (\Throwable $e) {
                    $last = $e->getMessage();
                }
            }
        }

        throw new RuntimeException('Overpass: '.$last);
    }

    // ---- OSM -> GeoJSON ---------------------------------------------------

    private function key(array $pt): string
    {
        return sprintf('%.7f,%.7f', $pt[0], $pt[1]);
    }

    /** Stitch relation member ways into closed rings. */
    private function closeRings(array $ways): array
    {
        $segs = array_values(array_filter($ways, fn ($w) => count($w) >= 2));
        $used = array_fill(0, count($segs), false);
        $rings = [];

        for ($i = 0; $i < count($segs); $i++) {
            if ($used[$i]) {
                continue;
            }
            $used[$i] = true;
            $ring = $segs[$i];
            $guard = 0;
            while ($this->key($ring[0]) !== $this->key($ring[count($ring) - 1]) && $guard++ < 10000) {
                $grew = false;
                for ($j = 0; $j < count($segs); $j++) {
                    if ($used[$j]) {
                        continue;
                    }
                    $s = $segs[$j];
                    $head = $this->key($ring[0]);
                    $tail = $this->key($ring[count($ring) - 1]);
                    if ($this->key($s[0]) === $tail) {
                        array_push($ring, ...array_slice($s, 1));
                    } elseif ($this->key($s[count($s) - 1]) === $tail) {
                        array_push($ring, ...array_slice(array_reverse($s), 1));
                    } elseif ($this->key($s[count($s) - 1]) === $head) {
                        $ring = array_merge(array_slice($s, 0, -1), $ring);
                    } elseif ($this->key($s[0]) === $head) {
                        $ring = array_merge(array_slice(array_reverse($s), 0, -1), $ring);
                    } else {
                        continue;
                    }
                    $used[$j] = true;
                    $grew = true;
                }
                if (! $grew) {
                    break;
                }
            }
            if (count($ring) >= 4) {
                if ($this->key($ring[0]) !== $this->key($ring[count($ring) - 1])) {
                    $ring[] = $ring[0];
                }
                $rings[] = $ring;
            }
        }

        return $rings;
    }

    private function ringArea(array $ring): float
    {
        $s = 0.0;
        for ($i = 0, $n = count($ring) - 1; $i < $n; $i++) {
            $s += $ring[$i][0] * $ring[$i + 1][1] - $ring[$i + 1][0] * $ring[$i][1];
        }

        return abs($s) / 2;
    }

    private function geomArea(array $geom): float
    {
        $polys = ($geom['type'] ?? '') === 'MultiPolygon' ? $geom['coordinates'] : [$geom['coordinates'] ?? []];

        return array_sum(array_map(fn ($p) => empty($p[0]) ? 0 : $this->ringArea($p[0]), $polys));
    }

    /** A point guaranteed inside the geometry (label anchor / membership). */
    private function representativePoint(array $geom): array
    {
        $polys = $geom['type'] === 'MultiPolygon' ? $geom['coordinates'] : [$geom['coordinates']];
        usort($polys, fn ($a, $b) => $this->ringArea($b[0]) <=> $this->ringArea($a[0]));
        $best = $polys[0];
        $ring = $best[0];

        $n = count($ring) - 1;
        $a = $cx = $cy = 0.0;
        for ($i = 0; $i < $n; $i++) {
            $cross = $ring[$i][0] * $ring[$i + 1][1] - $ring[$i + 1][0] * $ring[$i][1];
            $a += $cross;
            $cx += ($ring[$i][0] + $ring[$i + 1][0]) * $cross;
            $cy += ($ring[$i][1] + $ring[$i + 1][1]) * $cross;
        }
        $c = abs($a) < 1e-14 ? $ring[0] : [$cx / (3 * $a), $cy / (3 * $a)];
        if (Geo::geometryContains(['type' => 'Polygon', 'coordinates' => $best], $c[1], $c[0])) {
            return [round($c[0], 6), round($c[1], 6)];
        }

        // Concave shape: middle of the widest inside span on a horizontal scanline.
        $ys = array_column($ring, 1);
        $y = (min($ys) + max($ys)) / 2;
        $xs = [];
        foreach ($best as $r) {
            for ($i = 0, $m = count($r) - 1; $i < $m; $i++) {
                [$x1, $y1] = $r[$i];
                [$x2, $y2] = $r[$i + 1];
                if (($y1 > $y) !== ($y2 > $y)) {
                    $xs[] = ($x2 - $x1) * ($y - $y1) / ($y2 - $y1) + $x1;
                }
            }
        }
        sort($xs);
        $px = $c[0];
        $width = -1;
        for ($i = 0; $i + 1 < count($xs); $i += 2) {
            if ($xs[$i + 1] - $xs[$i] > $width) {
                $width = $xs[$i + 1] - $xs[$i];
                $px = ($xs[$i] + $xs[$i + 1]) / 2;
            }
        }

        return [round($px, 6), round($y, 6)];
    }

    /** Overpass `out geom` elements to GeoJSON features (closed ways and multipolygon relations). */
    public function toFeatures(array $elements): array
    {
        $features = [];
        foreach ($elements as $el) {
            $tags = $el['tags'] ?? [];
            $name = $tags['name:az'] ?? $tags['name'] ?? '';
            if ($name === '') {
                continue;
            }
            $geom = null;
            $centre = null;

            if (($el['type'] ?? '') === 'way' && ! empty($el['geometry'])) {
                $ring = array_map(fn ($p) => [(float) $p['lon'], (float) $p['lat']], $el['geometry']);
                if (count($ring) < 4 || $this->key($ring[0]) !== $this->key($ring[count($ring) - 1]) || $this->ringArea($ring) < 1e-9) {
                    continue;
                }
                $geom = ['type' => 'Polygon', 'coordinates' => [$ring]];
            } elseif (($el['type'] ?? '') === 'relation' && ! empty($el['members'])) {
                $outer = $inner = [];
                foreach ($el['members'] as $m) {
                    if (($m['role'] ?? '') === 'admin_centre' && ($m['type'] ?? '') === 'node' && isset($m['lat'], $m['lon'])) {
                        $centre = [round((float) $m['lon'], 6), round((float) $m['lat'], 6)];
                        continue;
                    }
                    if (($m['type'] ?? '') !== 'way' || empty($m['geometry'])) {
                        continue;
                    }
                    $pts = array_map(fn ($p) => [(float) $p['lon'], (float) $p['lat']], $m['geometry']);
                    ($m['role'] ?? '') === 'inner' ? $inner[] = $pts : $outer[] = $pts;
                }
                $outers = array_values(array_filter($this->closeRings($outer), fn ($r) => $this->ringArea($r) > 1e-9));
                $inners = array_values(array_filter($this->closeRings($inner), fn ($r) => $this->ringArea($r) > 1e-9));
                if (! $outers) {
                    continue;
                }
                $polys = [];
                foreach ($outers as $o) {
                    $poly = [$o];
                    foreach ($inners as $h) {
                        if (Geo::geometryContains(['type' => 'Polygon', 'coordinates' => [$o]], $h[0][1], $h[0][0])) {
                            $poly[] = $h;
                        }
                    }
                    $polys[] = $poly;
                }
                $geom = count($polys) === 1 ? ['type' => 'Polygon', 'coordinates' => $polys[0]] : ['type' => 'MultiPolygon', 'coordinates' => $polys];
            }

            if (! $geom) {
                continue;
            }
            $center = $centre !== null && Geo::geometryContains($geom, $centre[1], $centre[0]) ? $centre : $this->representativePoint($geom);

            $features[] = [
                'type' => 'Feature',
                'id' => ($el['type'][0] ?? 'x').$el['id'],
                'properties' => [
                    'osm_type' => $el['type'],
                    'osm_id' => $el['id'],
                    'name' => $name,
                    'kind' => $this->classify($tags),
                    'center' => $center,
                ],
                'geometry' => $geom,
            ];
        }

        return $features;
    }

    /** Azerbaijani administrative terms from OSM tags. */
    private function classify(array $tags): string
    {
        $place = $tags['place'] ?? '';

        return match (true) {
            in_array($place, ['city', 'town'], true) => 'seher',
            in_array($place, ['village', 'hamlet'], true) => 'kend',
            $place === 'suburb' => 'qesebe',
            in_array($place, ['quarter', 'neighbourhood'], true) => 'mehelle',
            ($lv = (int) ($tags['admin_level'] ?? 0)) > 0 && $lv <= 8 => 'rayon',
            $lv >= 9 => 'qesebe',
            default => 'diger',
        };
    }
}
