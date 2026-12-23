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
    private const SKILL_COLD = 1;

    public function __construct(private string $url, private int $timeout = 60)
    {
    }

    public function solve(RoutingProblem $problem): RoutingSolution
    {
        [$dLat, $dLng] = $problem->depot;
        $unlimited = $this->totals($problem->jobs);

        $payload = [
            'vehicles' => array_map(fn (array $v) => array_filter([
                'id' => $v['id'],
                'profile' => 'car',
                'start' => [$dLng, $dLat],
                'end' => $problem->returnToDepot ? [$dLng, $dLat] : null,
                'capacity' => $this->capacity($v, $unlimited),
                'time_window' => $v['shift'],
                'skills' => ! empty($v['cold']) ? [self::SKILL_COLD] : null,
                'breaks' => ! empty($v['break']) ? [[
                    'id' => 1, 'time_windows' => [[$v['break'][0], $v['break'][1]]], 'service' => $v['break'][2],
                ]] : null,
            ], fn ($x) => $x !== null), $problem->vehicles),
            'jobs' => array_map(fn (array $j) => array_filter([
                'id' => $j['id'],
                'location' => [$j['lng'], $j['lat']],
                'service' => $j['service_s'],
                'delivery' => $this->amount($j['weight'], $j['volume'], $j['pallets'] ?? 0),
                'pickup' => $this->amount($j['pickup_weight'] ?? 0, $j['pickup_volume'] ?? 0, $j['pickup_pallets'] ?? 0),
                'skills' => ! empty($j['cold']) ? [self::SKILL_COLD] : null,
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
                    // A break is time spent, not driven.
                    $prevArrival = ($prevArrival ?? $step['arrival']) + ($step['service'] ?? 0) + ($step['waiting_time'] ?? 0);
                    continue;
                }
                $distance = (int) ($step['distance'] ?? 0);
                $steps[] = [
                    'job_id' => (int) $step['job'],
                    'arrival_s' => (int) $step['arrival'],
                    'distance_m' => $distance - $prevDistance,
                    'duration_s' => max(0, (int) ($step['arrival'] - ($prevArrival ?? $step['arrival']))),
                    'wait_s' => (int) ($step['waiting_time'] ?? 0),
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

    /** kg, m³ and pallets as integers (VROOM amounts have no decimals). @return array{0: int, 1: int, 2: int} */
    private function amount(float $kg, float $m3, float $pallets): array
    {
        return [(int) round($kg * 1000), (int) round($m3 * 1000), (int) round($pallets * 100)];
    }

    /** Everything there is to carry: the capacity given to a vehicle without a limit. */
    private function totals(array $jobs): array
    {
        $sum = [0, 0, 0];
        foreach ($jobs as $j) {
            foreach ([$this->amount($j['weight'], $j['volume'], $j['pallets'] ?? 0),
                $this->amount($j['pickup_weight'] ?? 0, $j['pickup_volume'] ?? 0, $j['pickup_pallets'] ?? 0)] as $amount) {
                foreach ($amount as $i => $value) {
                    $sum[$i] += $value;
                }
            }
        }

        return $sum;
    }

    /** VROOM reads capacity 0 as "carries nothing", so an unknown capacity must be sent as "enough". */
    private function capacity(array $vehicle, array $unlimited): array
    {
        $limits = $this->amount($vehicle['capacity_kg'], $vehicle['capacity_m3'], $vehicle['capacity_pallets'] ?? 0);

        return array_map(fn (int $limit, int $all) => $limit > 0 ? $limit : $all, $limits, $unlimited);
    }
}
