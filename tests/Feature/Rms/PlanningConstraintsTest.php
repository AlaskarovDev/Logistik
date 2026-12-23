<?php

namespace Tests\Feature\Rms;

use App\Enums\OrderStatus;
use App\Enums\TripStatus;
use App\Models\Customer;
use App\Models\Driver;
use App\Models\Item;
use App\Models\Order;
use App\Models\Tenant;
use App\Models\Trip;
use App\Models\Vehicle;
use App\Models\Warehouse;
use App\Services\Orders\OrderService;
use App\Services\Routing\PlanningException;
use App\Services\Routing\PlanningService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class PlanningConstraintsTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $tenant;

    private Warehouse $warehouse;

    private Carbon $date;

    protected function setUp(): void
    {
        parent::setUp();
        config(['integrations.routing.vroom_url' => null, 'integrations.routing.osrm_url' => null]);
        $this->tenant = $this->makeTenant();
        $this->actAsTenant($this->tenant);
        $this->warehouse = Warehouse::create(['code' => 'MAIN', 'name' => 'Main', 'lat' => 40.38, 'lng' => 49.85]);
        $this->date = today()->addDay();
    }

    private function planning(): PlanningService
    {
        return app(PlanningService::class);
    }

    private function order(string $code, float $lat, float $kg, array $extra = []): Order
    {
        Customer::firstOrCreate(['code' => $code], ['name' => "Shop {$code}", 'lat' => $lat, 'lng' => 49.86]);

        return app(OrderService::class)->upsert([
            'customer_code' => $code,
            'lines' => [['sku' => 'X', 'name' => 'Box', 'quantity' => 1, 'unit_price' => 10, 'weight_kg' => $kg]],
            ...$extra,
        ], 'manual')[0];
    }

    private function vehicle(string $plate, array $attributes = []): Vehicle
    {
        return Vehicle::create(['plate' => $plate, 'capacity_kg' => 1000, ...$attributes]);
    }

    private function driver(string $code, array $attributes = []): Driver
    {
        return Driver::create(['code' => $code, 'name' => "Driver {$code}", ...$attributes]);
    }

    /** @param  list<Order>  $orders */
    private function trip(array $orders, ?Vehicle $vehicle, ?Driver $driver, array $attributes = []): Trip
    {
        return $this->planning()->createTrip($this->date, $this->warehouse, $vehicle, $driver, collect($orders)->pluck('id')->all(), null, $attributes)->fresh();
    }

    private function assertNotReady(Trip $trip, string $needle): void
    {
        try {
            $this->planning()->markReady($trip->fresh());
            $this->fail("trip must not become ready: {$needle}");
        } catch (PlanningException $e) {
            $this->assertStringContainsString($needle, $e->getMessage());
        }
        $this->assertSame(TripStatus::Draft, $trip->fresh()->status);
    }

    public function test_optimize_through_vroom_reorders_a_loaded_trip(): void
    {
        $trip = $this->trip([$this->order('A', 40.39, 300), $this->order('B', 40.42, 300), $this->order('C', 40.40, 300)],
            $this->vehicle('10-AA-001', ['capacity_kg' => 500]), $this->driver('D1'));
        [$a, $b, $c] = $trip->stops()->pluck('id')->all();

        config(['integrations.routing.vroom_url' => 'http://vroom.test']);
        // Behaves like the real engine: a job that does not fit the capacity stays unassigned.
        Http::fake(fn (Request $r) => $this->fakeVroom($r->data(), [$a, $c, $b]));

        $this->planning()->optimize($trip);

        $this->assertSame([$a, $c, $b], $trip->fresh()->stops()->pluck('id')->all());
        $this->assertSame('vroom', $trip->fresh()->optimizer);
    }

    public function test_unknown_vehicle_capacity_is_sent_to_vroom_as_enough(): void
    {
        $orders = [$this->order('A', 40.39, 300), $this->order('B', 40.42, 300)];
        $vehicle = $this->vehicle('10-AA-001', ['capacity_kg' => 0]);
        config(['integrations.routing.vroom_url' => 'http://vroom.test']);
        Http::fake(fn (Request $r) => $this->fakeVroom($r->data(), [1, 2]));

        $result = $this->planning()->autoPlan($this->date, $this->warehouse, [$vehicle->id], collect($orders)->pluck('id')->all());

        $this->assertCount(1, $result['trips']);
        $this->assertCount(0, $result['unassigned']);
        // The optimizer's own timeline is what the trip shows.
        $stops = $result['trips'][0]->stops()->get();
        $this->assertSame(['08:10', '08:40'], $stops->map(fn ($s) => $s->planned_arrival_at->format('H:i'))->all());
        $this->assertSame('09:10', $result['trips'][0]->fresh()->planned_end_at->format('H:i'));
    }

    private function fakeVroom(array $payload, array $order)
    {
        $vehicle = $payload['vehicles'][0];
        $jobs = collect($payload['jobs'])->keyBy('id');
        $load = collect([0, 1, 2])->map(fn ($i) => $jobs->sum(fn ($j) => $j['delivery'][$i]));
        if ($load->contains(fn ($sum, $i) => $sum > $vehicle['capacity'][$i])) {
            return Http::response(['code' => 0, 'routes' => [], 'unassigned' => $jobs->map(fn ($j) => ['id' => $j['id']])->values()->all()]);
        }
        $steps = [['type' => 'start', 'arrival' => 28800]];
        foreach ($order as $i => $id) {
            $steps[] = ['type' => 'job', 'job' => $id, 'arrival' => 28800 + 600 + $i * 1800, 'service' => 600, 'distance' => ($i + 1) * 1000];
        }
        $steps[] = ['type' => 'end', 'arrival' => 33000];

        return Http::response(['code' => 0, 'unassigned' => [], 'routes' => [['vehicle' => $vehicle['id'], 'distance' => 9000, 'duration' => 1200, 'steps' => $steps]]]);
    }

    public function test_eta_follows_a_new_stop_order(): void
    {
        $trip = $this->trip([$this->order('A', 40.39, 10), $this->order('B', 40.45, 10), $this->order('C', 40.50, 10)], null, null);
        $reversed = array_reverse($trip->stops()->pluck('id')->all());

        $this->planning()->reorder($trip, $reversed);

        $stops = $trip->fresh()->stops()->get();
        $this->assertSame($reversed, $stops->pluck('id')->all());
        $etas = $stops->map(fn ($s) => $s->eta_at->timestamp)->all();
        $this->assertSame($etas, collect($etas)->sort()->values()->all(), 'ETAs must rise along the route');
        $this->assertTrue($stops->every(fn ($s) => $s->eta_at->eq($s->planned_arrival_at)));
    }

    public function test_driver_reoptimizing_on_the_road_gets_etas_from_now(): void
    {
        $this->date = today();
        $trip = $this->trip([$this->order('A', 40.39, 10), $this->order('B', 40.45, 10)], $this->vehicle('10-AA-001'), $this->driver('D1'));
        $this->planning()->markReady($trip);
        $this->travelTo(today()->setTime(14, 0));
        $this->planning()->start($trip->fresh());

        $this->planning()->reoptimizeFrom($trip->fresh(), 40.46, 49.86);

        $stops = $trip->fresh()->stops()->with('customer')->get();
        $this->assertSame(['B', 'A'], $stops->map(fn ($s) => $s->customer->code)->all());
        $this->assertTrue($stops[0]->eta_at->between(today()->setTime(14, 0), today()->setTime(14, 30)));
        $this->assertTrue($stops[1]->eta_at->gt($stops[0]->eta_at));
    }

    public function test_expired_documents_block_dispatch_unless_the_company_turns_the_check_off(): void
    {
        $vehicle = $this->vehicle('10-AA-001', ['insurance_expires_at' => today()]);
        $driver = $this->driver('D1', ['license_expires_at' => today()->addYear()]);
        $trip = $this->trip([$this->order('A', 40.39, 10)], $vehicle, $driver);
        $this->assertNotReady($trip, 'Sığorta bitib');

        $vehicle->update(['insurance_expires_at' => $this->date]); // valid on the day of the trip
        $driver->update(['license_expires_at' => today()->subDay()]);
        $this->assertNotReady($trip, 'Sürücülük vəsiqəsi bitib');

        $this->tenant->update(['settings' => ['planning' => ['check_documents' => false]]]);
        $this->actAsTenant($this->tenant->fresh());
        $this->planning()->markReady($trip->fresh());
        $this->assertSame(TripStatus::Ready, $trip->fresh()->status);
    }

    public function test_overload_blocks_dispatch_and_respects_tolerance(): void
    {
        $trip = $this->trip([$this->order('A', 40.39, 600), $this->order('B', 40.40, 450)], $this->vehicle('10-AA-001'), $this->driver('D1'));
        $this->assertNotReady($trip, 'Çəki tutumu aşılıb: 1050 / 1000');

        $this->tenant->update(['settings' => ['planning' => ['overload_tolerance_pct' => 5]]]);
        $this->actAsTenant($this->tenant->fresh());
        $this->planning()->markReady($trip->fresh());

        // Adding to an approved trip is checked too, and nothing changes when it fails.
        $extra = $this->order('C', 40.41, 100);
        try {
            $this->planning()->addOrders($trip->fresh(), [$extra->id]);
            $this->fail('overload');
        } catch (PlanningException) {
        }
        $this->assertSame(OrderStatus::New, $extra->fresh()->status);
        $this->assertSame(2, $trip->fresh()->orders()->count());
    }

    public function test_collected_goods_use_the_space_freed_by_deliveries(): void
    {
        $delivery = $this->order('A', 40.39, 900);
        $return = $this->order('B', 40.40, 900, ['type' => 'return']);
        $vehicle = $this->vehicle('10-AA-001');

        $result = $this->planning()->autoPlan($this->date, $this->warehouse, [$vehicle->id], [$delivery->id, $return->id]);
        $this->assertCount(1, $result['trips']);
        $this->assertCount(0, $result['unassigned'], '900 kg out, then 900 kg back fits a 1000 kg vehicle');

        $trip = $result['trips'][0]->fresh();
        $this->assertSame([], $this->planning()->readinessIssues($trip));
        $this->assertSame(90.0, $trip->weightUtilization(), 'the fullest moment, not deliveries plus returns');

        // Collecting first would put 1800 kg on board.
        $this->planning()->reorder($trip, array_reverse($trip->stops()->pluck('id')->all()));
        $this->assertStringContainsString('1800', implode($this->planning()->readinessIssues($trip->fresh())));
        $this->assertSame(180.0, $trip->fresh()->weightUtilization());
    }

    public function test_vehicle_and_driver_cannot_have_two_trips_with_the_same_number_a_day(): void
    {
        $vehicle = $this->vehicle('10-AA-001');
        $driver = $this->driver('D1');
        $first = $this->trip([$this->order('A', 40.39, 10)], $vehicle, $driver);
        $second = $this->trip([$this->order('B', 40.40, 10)], $vehicle, $driver, ['reys_no' => 1]);
        $this->planning()->markReady($first);
        $this->assertNotReady($second, $first->number);

        // The next number is chosen by itself and the trip leaves after the first one is back.
        $third = $this->trip([$this->order('C', 40.41, 10)], $vehicle, $driver);
        $this->assertSame(2, $third->reys_no);
        $this->assertTrue($third->planned_start_at->gte($first->fresh()->planned_end_at->addMinutes(30)));
        $this->planning()->markReady($third);
    }

    public function test_leftovers_are_loaded_on_a_second_trip_of_the_same_vehicle(): void
    {
        $orders = collect(range(1, 4))->map(fn ($i) => $this->order("C{$i}", 40.39 + $i * 0.004, 450));
        $vehicle = $this->vehicle('10-AA-001');

        $once = $this->planning()->autoPlan($this->date, $this->warehouse, [$vehicle->id], $orders->pluck('id')->all());
        $this->assertCount(2, $once['unassigned']);
        $this->planning()->cancel($once['trips'][0]->fresh());

        $twice = $this->planning()->autoPlan($this->date, $this->warehouse, [$vehicle->id], $orders->pluck('id')->all(), tripsPerVehicle: 2);
        $this->assertCount(0, $twice['unassigned']);
        $this->assertSame([1, 2], $twice['trips']->pluck('reys_no')->all());
        $this->assertTrue($twice['trips'][1]->fresh()->planned_start_at->gte($twice['trips'][0]->fresh()->planned_end_at->addMinutes(30)));
    }

    public function test_pallets_and_cold_goods_limit_the_vehicle(): void
    {
        Item::create(['sku' => 'ICE', 'name' => 'Dondurma', 'requires_cold' => true, 'qty_per_pallet' => 100, 'weight_kg' => 0.1]);
        $cold = $this->order('A', 40.39, 0, ['lines' => [['sku' => 'ICE', 'quantity' => 250]]]);
        $this->assertSame(2.5, $cold->fresh()->total_pallets);
        $this->assertTrue($cold->fresh()->requires_cold);

        $dry = $this->vehicle('10-AA-001', ['capacity_pallets' => 10]);
        $small = $this->vehicle('10-AA-002', ['capacity_pallets' => 2, 'is_refrigerated' => true]);
        $plan = fn (array $vehicles) => $this->planning()->autoPlan($this->date, $this->warehouse, collect($vehicles)->pluck('id')->all(), [$cold->id]);
        $this->assertCount(0, $plan([$dry, $small])['trips']);

        $reefer = $this->vehicle('10-AA-003', ['capacity_pallets' => 3, 'is_refrigerated' => true]);
        $trips = $plan([$dry, $small, $reefer])['trips'];
        $this->assertSame([$reefer->id], $trips->pluck('vehicle_id')->all());

        $trips[0]->update(['vehicle_id' => $dry->id, 'driver_id' => $this->driver('D1')->id]);
        $this->assertNotReady($trips[0], 'Soyuducu');
    }

    public function test_break_moves_later_stops(): void
    {
        $orders = [$this->order('A', 40.39, 10), $this->order('B', 40.40, 10)];
        $plain = $this->trip($orders, null, $this->driver('D1'));
        $gap = fn (Trip $t) => (int) $t->stops()->get()->pipe(fn ($s) => $s[0]->planned_arrival_at->diffInMinutes($s[1]->planned_arrival_at));
        $before = $gap($plain);

        $plain->driver->update(['break_from' => '08:00', 'break_to' => '10:00', 'break_minutes' => 45]);
        $this->planning()->recalculate($plain->fresh());
        $this->assertSame($before + 45, $gap($plain->fresh()));
    }

    public function test_credit_limit_is_a_warning_only(): void
    {
        $a = $this->order('A', 40.39, 10);
        $a->customer->update(['credit_limit' => 5]);
        $trip = $this->trip([$a->fresh()], $this->vehicle('10-AA-001'), $this->driver('D1'));

        $this->assertStringContainsString('Shop A', implode($this->planning()->readinessWarnings($trip->fresh())));
        $this->planning()->markReady($trip);
    }
}
