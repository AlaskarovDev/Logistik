<?php

namespace App\Services\Routing;

/**
 * Engine-neutral vehicle routing problem. Times are seconds since midnight
 * of the planning day; coordinates are [lat, lng].
 */
final class RoutingProblem
{
    /**
     * @param  array{0: float, 1: float}  $depot
     * @param  list<array{id: int, capacity_kg: float, capacity_m3: float, shift: array{0: int, 1: int}}>  $vehicles
     * @param  list<array{id: int, lat: float, lng: float, weight: float, volume: float, service_s: int, window: array{0: int, 1: int}|null}>  $jobs
     */
    public function __construct(
        public readonly array $depot,
        public readonly array $vehicles,
        public readonly array $jobs,
        public readonly bool $returnToDepot = true,
    ) {
    }
}
