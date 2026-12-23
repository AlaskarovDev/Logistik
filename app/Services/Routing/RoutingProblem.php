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
     * A capacity of 0 means "not limited". Jobs may carry goods to the customer
     * (weight/volume/pallets) and collect goods there (pickup_*). A cold job only
     * goes on a cold vehicle. "break" is [earliest start, latest start, seconds].
     *
     * @param  list<array{id: int, capacity_kg: float, capacity_m3: float, shift: array{0: int, 1: int}, capacity_pallets?: float, cold?: bool, break?: array{0: int, 1: int, 2: int}|null}>  $vehicles
     * @param  list<array{id: int, lat: float, lng: float, weight: float, volume: float, service_s: int, window: array{0: int, 1: int}|null, pallets?: float, pickup_weight?: float, pickup_volume?: float, pickup_pallets?: float, cold?: bool}>  $jobs
     */
    public function __construct(
        public readonly array $depot,
        public readonly array $vehicles,
        public readonly array $jobs,
        public readonly bool $returnToDepot = true,
    ) {
    }
}
