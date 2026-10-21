<?php

namespace App\Services\Routing;

final class RoutingSolution
{
    /**
     * @param  list<array{vehicle_id: int, steps: list<array{job_id: int, arrival_s: int, distance_m: int, duration_s: int}>, distance_m: int, duration_s: int, start_s: int, end_s: int, geometry: list<array{0: float, 1: float}>|null}>  $routes
     * @param  list<int>  $unassigned  job ids
     */
    public function __construct(
        public readonly array $routes,
        public readonly array $unassigned,
        public readonly string $engine,
    ) {
    }
}
