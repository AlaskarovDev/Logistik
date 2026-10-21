<?php

namespace Tests\Feature\Rms;

use App\Enums\OrderStatus;
use App\Enums\TripStatus;
use App\Models\Customer;
use App\Models\Driver;
use App\Models\Order;
use App\Models\Tenant;
use App\Models\Vehicle;
use App\Models\Warehouse;
use App\Services\Orders\OrderService;
use App\Services\Routing\PlanningException;
use App\Services\Routing\PlanningService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

class PlanningServiceTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $tenant;

    private Warehouse $warehouse;

    protected function setUp(): void
    {
        parent::setUp();
        config(['integrations.routing.vroom_url' => null, 'integrations.routing.osrm_url' => null]);
        $this->tenant = $this->makeTenant();
        $this->actAsTenant($this->tenant);
        $this->warehouse = Warehouse::create(['code' => 'MAIN', 'name' => 'Main', 'lat' => 40.38, 'lng' => 49.85]);
    }

    private function order(string $code, float $lat, float $kg, array $extra = []): Order
    {
        Customer::firstOrCreate(['code' => $code], ['name' => "Shop {$code}", 'lat' => $lat, 'lng' => 49.86]);

        return app(OrderService::class)->upsert([
            'customer_code' => $code,
            'delivery_date' => '2026-10-23',
            'lines' => [['sku' => 'X', 'name' => 'Box', 'quantity' => 1, 'unit_price' => 10, 'weight_kg' => $kg]],
            ...$extra,
        ], 'manual')[0];
    }

    private function vehicle(string $plate, float $kg): Vehicle
    {
        return Vehicle::create(['plate' => $plate, 'capacity_kg' => $kg, 'capacity_m3' => 0]);
    }

    public function test_auto_plan_splits_orders_by_capacity(): void
    {
        $orders = collect(range(1, 5))->map(fn ($i) => $this->order("C{$i}", 40.39 + $i * 0.005, 300));
        $v1 = $this->vehicle('10-AA-001', 700);
        $v2 = $this->vehicle('10-AA-002', 700);
        $driver = Driver::create(['code' => 'D1', 'name' => 'Ali', 'default_vehicle_id' => $v1->id]);

        $result = app(PlanningService::class)->autoPlan(Carbon::parse('2026-10-23'), $this->warehouse, [$v1->id, $v2->id], $orders->pluck('id')->all());

        $this->assertSame('heuristic', $result['engine']);
        $this->assertCount(2, $result['trips']);
        $this->assertCount(1, $result['unassigned'], '5 x 300 kg, capacity 2 x 700 kg => 4 fit');
        foreach ($result['trips'] as $trip) {
            $this->assertLessThanOrEqual(700, $trip->total_weight_kg);
            $this->assertSame(TripStatus::Draft, $trip->status);
            $this->assertGreaterThan(0, $trip->planned_distance_m);
        }
        $this->assertSame($driver->id, $result['trips']->firstWhere('vehicle_id', $v1->id)->driver_id);
        $this->assertSame(4, Order::query()->status(OrderStatus::Planned)->count());
        $this->assertSame(OrderStatus::New, $result['unassigned']->first()->status);
    }

    public function test_orders_of_the_same_customer_share_one_stop(): void
    {
        $a = $this->order('C1', 40.39, 10);
        $b = $this->order('C1', 40.39, 10);
        $service = app(PlanningService::class);

        $trip = $service->createTrip(Carbon::parse('2026-10-23'), $this->warehouse, null, null, [$a->id, $b->id]);

        $this->assertSame(1, $trip->fresh()->stops_count);
        $this->assertSame(2, $trip->fresh()->orders_count);
    }

    public function test_remove_order_returns_it_to_the_pool_and_drops_empty_stop(): void
    {
        $a = $this->order('C1', 40.39, 10);
        $b = $this->order('C2', 40.40, 10);
        $service = app(PlanningService::class);
        $trip = $service->createTrip(Carbon::parse('2026-10-23'), $this->warehouse, null, null, [$a->id, $b->id]);

        $service->removeOrder($a->fresh());

        $this->assertSame(OrderStatus::New, $a->fresh()->status);
        $this->assertNull($a->fresh()->trip_id);
        $this->assertSame(1, $trip->fresh()->stops_count);
        $this->assertSame(1, $trip->stops()->first()->sequence);
    }

    public function test_trip_lifecycle(): void
    {
        $a = $this->order('C1', 40.39, 10);
        $service = app(PlanningService::class);
        $trip = $service->createTrip(Carbon::parse('2026-10-23'), $this->warehouse, null, null, [$a->id]);

        try {
            $service->markReady($trip);
            $this->fail('driver and vehicle are required');
        } catch (PlanningException) {
        }

        $trip->update([
            'vehicle_id' => $this->vehicle('10-AA-003', 1000)->id,
            'driver_id' => Driver::create(['code' => 'D2', 'name' => 'Vusal'])->id,
        ]);
        $service->markReady($trip);
        $service->start($trip->fresh());
        $this->assertSame(OrderStatus::InTransit, $a->fresh()->status);

        $this->expectException(PlanningException::class);
        $service->complete($trip->fresh());
    }

    public function test_forced_completion_marks_open_orders_failed_and_they_can_be_replanned(): void
    {
        $a = $this->order('C1', 40.39, 10);
        $service = app(PlanningService::class);
        $vehicle = $this->vehicle('10-AA-004', 1000);
        $driver = Driver::create(['code' => 'D3', 'name' => 'Murad']);
        $trip = $service->createTrip(Carbon::parse('2026-10-23'), $this->warehouse, $vehicle, $driver, [$a->id]);
        $service->markReady($trip);
        $service->start($trip->fresh());

        $service->complete($trip->fresh(), ['force' => true]);

        $this->assertSame(TripStatus::Completed, $trip->fresh()->status);
        $this->assertSame(OrderStatus::Failed, $a->fresh()->status);

        $next = $service->createTrip(Carbon::parse('2026-10-24'), $this->warehouse, $vehicle, $driver, [$a->id]);
        $this->assertSame($next->id, $a->fresh()->trip_id);
        $this->assertSame(OrderStatus::Planned, $a->fresh()->status);
    }

    public function test_cancel_releases_orders(): void
    {
        $a = $this->order('C1', 40.39, 10);
        $service = app(PlanningService::class);
        $trip = $service->createTrip(Carbon::parse('2026-10-23'), $this->warehouse, null, null, [$a->id]);

        $service->cancel($trip);

        $this->assertSame(TripStatus::Cancelled, $trip->fresh()->status);
        $this->assertSame(OrderStatus::New, $a->fresh()->status);
        $this->assertSame(0, $trip->stops()->count());
    }

    public function test_trip_numbers_are_sequential_per_day(): void
    {
        $service = app(PlanningService::class);
        $date = Carbon::parse('2026-10-23');

        $this->assertSame('R-261023-001', $service->createTrip($date, $this->warehouse, null, null)->number);
        $this->assertSame('R-261023-002', $service->createTrip($date, $this->warehouse, null, null)->number);
    }
}
