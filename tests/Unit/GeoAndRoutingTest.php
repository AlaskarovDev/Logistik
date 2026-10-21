<?php

namespace Tests\Unit;

use App\Services\Routing\HeuristicEngine;
use App\Services\Routing\Polyline;
use App\Services\Routing\RoutingProblem;
use App\Support\Geo\Geo;
use PHPUnit\Framework\TestCase;

class GeoAndRoutingTest extends TestCase
{
    public function test_distance_baku_to_sumgait_is_about_27km(): void
    {
        $meters = Geo::distance(40.4093, 49.8671, 40.5897, 49.6686);
        $this->assertEqualsWithDelta(26_500, $meters, 1_500);
    }

    public function test_polygon_contains_with_holes_and_multipolygons(): void
    {
        $square = ['type' => 'Polygon', 'coordinates' => [
            [[49.0, 40.0], [50.0, 40.0], [50.0, 41.0], [49.0, 41.0], [49.0, 40.0]],
            [[49.4, 40.4], [49.6, 40.4], [49.6, 40.6], [49.4, 40.6], [49.4, 40.4]],
        ]];

        $this->assertTrue(Geo::geometryContains($square, 40.2, 49.2));
        $this->assertFalse(Geo::geometryContains($square, 40.5, 49.5), 'inside the hole');
        $this->assertFalse(Geo::geometryContains($square, 42.0, 49.5));

        $multi = ['type' => 'Feature', 'geometry' => ['type' => 'MultiPolygon', 'coordinates' => [
            [[[0, 0], [1, 0], [1, 1], [0, 1], [0, 0]]],
            [[[49.0, 40.0], [50.0, 40.0], [50.0, 41.0], [49.0, 41.0], [49.0, 40.0]]],
        ]]];
        $this->assertTrue(Geo::geometryContains($multi, 40.2, 49.2));
    }

    public function test_polyline_decoding(): void
    {
        // Example from Google's encoded polyline documentation.
        $points = Polyline::decode('_p~iF~ps|U_ulLnnqC_mqNvxq`@');
        $this->assertSame([[38.5, -120.2], [40.7, -120.95], [43.252, -126.453]], $points);
    }

    public function test_heuristic_respects_capacity_and_reports_unassigned(): void
    {
        $jobs = [];
        foreach (range(1, 6) as $i) {
            $jobs[] = ['id' => $i, 'lat' => 40.40 + $i * 0.01, 'lng' => 49.85, 'weight' => 400.0, 'volume' => 0.5, 'service_s' => 600, 'window' => null];
        }
        $problem = new RoutingProblem(
            depot: [40.38, 49.85],
            vehicles: [
                ['id' => 10, 'capacity_kg' => 1000, 'capacity_m3' => 10, 'shift' => [8 * 3600, 19 * 3600]],
                ['id' => 20, 'capacity_kg' => 1000, 'capacity_m3' => 10, 'shift' => [8 * 3600, 19 * 3600]],
            ],
            jobs: $jobs,
        );

        $solution = (new HeuristicEngine)->solve($problem);

        $this->assertCount(2, $solution->routes);
        foreach ($solution->routes as $route) {
            $this->assertLessThanOrEqual(2, count($route['steps']), '2 x 400 kg fits in 1000 kg, 3 does not');
            $this->assertGreaterThan(0, $route['distance_m']);
        }
        $this->assertCount(2, $solution->unassigned);
    }

    public function test_heuristic_honours_time_windows(): void
    {
        $problem = new RoutingProblem(
            depot: [40.38, 49.85],
            vehicles: [['id' => 1, 'capacity_kg' => 0, 'capacity_m3' => 0, 'shift' => [8 * 3600, 19 * 3600]]],
            jobs: [
                ['id' => 1, 'lat' => 40.39, 'lng' => 49.85, 'weight' => 1.0, 'volume' => 0.0, 'service_s' => 300, 'window' => [14 * 3600, 15 * 3600]],
                ['id' => 2, 'lat' => 40.395, 'lng' => 49.85, 'weight' => 1.0, 'volume' => 0.0, 'service_s' => 300, 'window' => null],
                ['id' => 3, 'lat' => 40.40, 'lng' => 49.85, 'weight' => 1.0, 'volume' => 0.0, 'service_s' => 300, 'window' => [7 * 3600, 7 * 3600 + 60]],
            ],
        );

        $solution = (new HeuristicEngine)->solve($problem);

        $this->assertSame([3], $solution->unassigned, 'window closed before the shift starts');
        $steps = collect($solution->routes[0]['steps'])->keyBy('job_id');
        $this->assertSame([2, 1], $steps->keys()->all(), 'no-window job first, then wait for the 14:00 window');
    }
}
