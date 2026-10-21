<?php

namespace App\Services\Routing;

use Illuminate\Support\Facades\Http;
use Throwable;

/** Road distances and route geometry from an OSRM server (optional). */
class OsrmClient
{
    public function __construct(private ?string $url)
    {
    }

    public function enabled(): bool
    {
        return filled($this->url);
    }

    /**
     * @param  list<array{0: float, 1: float}>  $points  [lat, lng]
     * @return array{distance_m: int, duration_s: int, legs: list<array{distance_m: int, duration_s: int}>, geometry: list<array{0: float, 1: float}>}|null
     */
    public function route(array $points): ?array
    {
        if (! $this->enabled() || count($points) < 2 || count($points) > 200) {
            return null;
        }

        $coordinates = implode(';', array_map(fn ($p) => sprintf('%.6f,%.6f', $p[1], $p[0]), $points));

        try {
            $response = Http::timeout(20)->get(rtrim($this->url, '/')."/route/v1/driving/{$coordinates}", [
                'overview' => 'full',
                'geometries' => 'polyline',
                'steps' => 'false',
            ]);
        } catch (Throwable $e) {
            report($e);

            return null;
        }

        $route = $response->json('routes.0');
        if (! $response->successful() || $route === null) {
            return null;
        }

        return [
            'distance_m' => (int) round($route['distance']),
            'duration_s' => (int) round($route['duration']),
            'legs' => array_map(fn ($leg) => ['distance_m' => (int) round($leg['distance']), 'duration_s' => (int) round($leg['duration'])], $route['legs']),
            'geometry' => Polyline::decode($route['geometry']),
        ];
    }
}
