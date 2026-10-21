<?php

namespace App\Services\Routing;

use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * VROOM (vroom-express) client. Capacities are sent as integers: grams and
 * litres, so fractional kg / m³ are not lost.
 */
class VroomEngine implements RoutingEngine
{
    public function __construct(private string $url, private int $timeout = 60)
    {
    }

    public function solve(RoutingProblem $problem): RoutingSolution
    {
        [$dLat, $dLng] = $problem->depot;

        $payload = [
            'vehicles' => array_map(fn (array $v) => array_filter([
                'id' => $v['id'],
                'profile' => 'car',
                'start' => [$dLng, $dLat],
                'end' => $problem->returnToDepot ? [$dLng, $dLat] : null,
                'capacity' => [(int) round($v['capacity_kg'] * 1000), (int) round($v['capacity_m3'] * 1000)],
                'time_window' => $v['shift'],
            ], fn ($x) => $x !== null), $problem->vehicles),
            'jobs' => array_map(fn (array $j) => array_filter([
                'id' => $j['id'],
                'location' => [$j['lng'], $j['lat']],
                'service' => $j['service_s'],
                'delivery' => [(int) round($j['weight'] * 1000), (int) round($j['volume'] * 1000)],
                'time_windows' => $j['window'] ? [$j['window']] : null,
            ], fn ($x) => $x !== null), $problem->jobs),
            'options' => ['g' => true],
        ];

        $response = Http::timeout($this->timeout)->acceptJson()->post(rtrim($this->url, '/'), $payload);
        if (! $response->successful() || $response->json('code') !== 0) {
            throw new RuntimeException('VROOM error: '.($response->json('error') ?? $response->status()));
        }

        $routes = [];
        foreach ($response->json('routes', []) as $route) {
            $steps = [];
            $prevDistance = 0;
            $prevArrival = null;
            $start = null;
            $end = null;
            foreach ($route['steps'] as $step) {
                if ($step['type'] === 'start') {
                    $start = $step['arrival'];
                    $prevArrival = $step['arrival'];
                    continue;
                }
                if ($step['type'] === 'end') {
                    $end = $step['arrival'];
                    continue;
                }
                if ($step['type'] !== 'job') {
                    continue;
                }
                $distance = (int) ($step['distance'] ?? 0);
                $steps[] = [
                    'job_id' => (int) $step['job'],
                    'arrival_s' => (int) $step['arrival'],
                    'distance_m' => $distance - $prevDistance,
                    'duration_s' => (int) ($step['arrival'] - ($prevArrival ?? $step['arrival'])),
                ];
                $prevDistance = $distance;
                $prevArrival = $step['arrival'] + ($step['service'] ?? 0) + ($step['waiting_time'] ?? 0);
            }

            $routes[] = [
                'vehicle_id' => (int) $route['vehicle'],
                'steps' => $steps,
                'distance_m' => (int) ($route['distance'] ?? 0),
                'duration_s' => (int) ($route['duration'] ?? 0),
                'start_s' => (int) ($start ?? 0),
                'end_s' => (int) ($end ?? 0),
                'geometry' => isset($route['geometry']) ? Polyline::decode($route['geometry']) : null,
            ];
        }

        return new RoutingSolution(
            $routes,
            array_map(fn ($u) => (int) $u['id'], $response->json('unassigned', [])),
            'vroom',
        );
    }
}
