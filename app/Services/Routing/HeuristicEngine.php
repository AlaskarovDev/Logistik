<?php

namespace App\Services\Routing;

use App\Support\Geo\Geo;

/**
 * Dependency-free fallback: capacity-aware nearest-neighbour construction
 * followed by 2-opt, on straight-line distance × road factor. Used when no
 * VROOM server is configured or reachable, so planning always works.
 */
class HeuristicEngine implements RoutingEngine
{
    private const ROAD_FACTOR = 1.35;

    private const SPEED_MPS = 30 / 3.6; // 30 km/h urban average

    public function solve(RoutingProblem $problem): RoutingSolution
    {
        $remaining = [];
        foreach ($problem->jobs as $job) {
            $remaining[$job['id']] = $job;
        }

        $routes = [];
        foreach ($problem->vehicles as $vehicle) {
            if ($remaining === []) {
                break;
            }

            $route = $this->buildRoute($problem, $vehicle, $remaining);
            if ($route === []) {
                continue;
            }

            $route = $this->twoOpt($vehicle, $problem->depot, $route, $problem->returnToDepot);
            $routes[] = $this->timeline($problem, $vehicle, $route);
        }

        return new RoutingSolution($routes, array_keys($remaining), 'heuristic');
    }

    /** @return list<array> jobs taken from $remaining */
    private function buildRoute(RoutingProblem $problem, array $vehicle, array &$remaining): array
    {
        $route = [];
        $load = ['out' => [0.0, 0.0, 0.0], 'peak' => [0.0, 0.0, 0.0]];
        $break = $vehicle['break'] ?? null;
        $position = $problem->depot;
        $time = $vehicle['shift'][0];

        while (true) {
            $best = null;
            $bestCost = INF;
            foreach ($remaining as $id => $job) {
                if (! $this->fits($vehicle, $load, $job)) {
                    continue;
                }
                $travel = $this->travelSeconds($position, [$job['lat'], $job['lng']]);
                $arrival = $time + $travel;
                if ($job['window'] && $arrival > $job['window'][1]) {
                    continue;
                }
                $start = $job['window'] ? max($arrival, $job['window'][0]) : $arrival;
                $back = $problem->returnToDepot ? $this->travelSeconds([$job['lat'], $job['lng']], $problem->depot) : 0;
                if ($start + $job['service_s'] + $back > $vehicle['shift'][1]) {
                    continue;
                }
                // Prefer close jobs; waiting for a window counts as cost too.
                $cost = $start - $time;
                if ($cost < $bestCost) {
                    $bestCost = $cost;
                    $best = $id;
                }
            }

            if ($best === null) {
                return $route;
            }

            $job = $remaining[$best];
            unset($remaining[$best]);
            $route[] = $job;
            $load = $this->loadWith($load, $job);
            $arrival = $time + $this->travelSeconds($position, [$job['lat'], $job['lng']]);
            $time = ($job['window'] ? max($arrival, $job['window'][0]) : $arrival) + $job['service_s'];
            $position = [$job['lat'], $job['lng']];
            if ($break !== null && $time >= $break[0]) {
                $time += $break[2];
                $break = null;
            }
        }
    }

    /**
     * Load after appending a job. A new delivery is on board from the depot on,
     * so it raises the load of every earlier leg; a pickup only from its stop on.
     * "out" is what is on board after the last stop, "peak" the fullest leg.
     */
    private function loadWith(array $load, array $job): array
    {
        $deliver = [$job['weight'], $job['volume'], $job['pallets'] ?? 0.0];
        $collect = [$job['pickup_weight'] ?? 0.0, $job['pickup_volume'] ?? 0.0, $job['pickup_pallets'] ?? 0.0];
        foreach ([0, 1, 2] as $i) {
            $load['out'][$i] += $collect[$i];
            $load['peak'][$i] = max($load['peak'][$i] + $deliver[$i], $load['out'][$i]);
        }

        return $load;
    }

    private function carries(array $vehicle, array $route): bool
    {
        $load = ['out' => [0.0, 0.0, 0.0], 'peak' => [0.0, 0.0, 0.0]];
        foreach ($route as $job) {
            if (! $this->fits($vehicle, $load, $job)) {
                return false;
            }
            $load = $this->loadWith($load, $job);
        }

        return true;
    }

    private function fits(array $vehicle, array $load, array $job): bool
    {
        if (! empty($job['cold']) && empty($vehicle['cold'])) {
            return false;
        }
        $peak = $this->loadWith($load, $job)['peak'];
        foreach ([$vehicle['capacity_kg'], $vehicle['capacity_m3'], $vehicle['capacity_pallets'] ?? 0] as $i => $limit) {
            if ($limit > 0 && $peak[$i] > $limit + 1e-6) {
                return false;
            }
        }

        return true;
    }

    /** 2-opt on distance only; time windows are re-checked by the timeline. */
    private function twoOpt(array $vehicle, array $depot, array $route, bool $closed): array
    {
        $n = count($route);
        if ($n < 4) {
            return $route;
        }

        $point = fn (int $i) => $i < 0 || $i >= $n ? $depot : [$route[$i]['lat'], $route[$i]['lng']];
        $improved = true;
        $guard = 0;
        while ($improved && $guard++ < 50) {
            $improved = false;
            for ($i = 0; $i < $n - 1; $i++) {
                for ($k = $i + 1; $k < $n; $k++) {
                    if (! $closed && $k === $n - 1) {
                        continue;
                    }
                    $a = $point($i - 1);
                    $b = $point($i);
                    $c = $point($k);
                    $d = $point($k + 1);
                    $delta = $this->meters($a, $c) + $this->meters($b, $d) - $this->meters($a, $b) - $this->meters($c, $d);
                    if ($delta < -1) {
                        $candidate = array_merge(array_slice($route, 0, $i), array_reverse(array_slice($route, $i, $k - $i + 1)), array_slice($route, $k + 1));
                        if ($this->respectsWindows($depot, $candidate) && $this->carries($vehicle, $candidate)) {
                            $route = $candidate;
                            $improved = true;
                        }
                    }
                }
            }
        }

        return $route;
    }

    private function respectsWindows(array $depot, array $route): bool
    {
        foreach ($route as $job) {
            if ($job['window'] !== null) {
                return false; // keep construction order when windows exist (cheap and safe)
            }
        }

        return true;
    }

    private function timeline(RoutingProblem $problem, array $vehicle, array $route): array
    {
        $time = $vehicle['shift'][0];
        $position = $problem->depot;
        $steps = [];
        $distance = 0;
        $break = $vehicle['break'] ?? null;

        foreach ($route as $job) {
            $meters = (int) round($this->meters($position, [$job['lat'], $job['lng']]));
            $travel = $this->travelSeconds($position, [$job['lat'], $job['lng']]);
            $arrival = $time + $travel;
            $start = $job['window'] ? max($arrival, $job['window'][0]) : $arrival;
            $steps[] = ['job_id' => $job['id'], 'arrival_s' => $arrival, 'distance_m' => $meters, 'duration_s' => $travel, 'wait_s' => $start - $arrival];
            $time = $start + $job['service_s'];
            if ($break !== null && $time >= $break[0]) {
                $time += $break[2];
                $break = null;
            }
            $position = [$job['lat'], $job['lng']];
            $distance += $meters;
        }

        if ($problem->returnToDepot) {
            $distance += (int) round($this->meters($position, $problem->depot));
            $time += $this->travelSeconds($position, $problem->depot);
        }

        return [
            'vehicle_id' => $vehicle['id'],
            'steps' => $steps,
            'distance_m' => $distance,
            'duration_s' => $time - $vehicle['shift'][0],
            'start_s' => $vehicle['shift'][0],
            'end_s' => $time,
            'geometry' => null,
        ];
    }

    private function meters(array $a, array $b): float
    {
        return Geo::distance($a[0], $a[1], $b[0], $b[1]) * self::ROAD_FACTOR;
    }

    private function travelSeconds(array $a, array $b): int
    {
        return (int) round($this->meters($a, $b) / self::SPEED_MPS);
    }
}
