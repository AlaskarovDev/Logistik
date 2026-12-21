<?php

namespace Tests\Feature\Rms;

use App\Enums\TripStatus;
use App\Filament\App\Pages\GroupBuilder;
use App\Models\Customer;
use App\Models\Driver;
use App\Models\Order;
use App\Models\Region;
use App\Models\Trip;
use App\Models\TripRemovedOrder;
use App\Models\Vehicle;
use App\Models\Warehouse;
use App\Models\Zone;
use App\Services\Orders\OrderService;
use App\Services\Routing\PlanningException;
use App\Services\Routing\PlanningService;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class GroupingTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['integrations.routing.vroom_url' => null, 'integrations.routing.osrm_url' => null]);
    }

    /** @return array{0: Region, 1: Vehicle, 2: Vehicle, 3: list<Order>} */
    private function seedGroupData(): array
    {
        $warehouse = Warehouse::create(['code' => 'W', 'name' => 'Depot', 'lat' => 40.38, 'lng' => 49.85]);
        $region = Region::create(['code' => 'LL', 'name' => 'Bakı', 'warehouse_id' => $warehouse->id]);
        $v1 = Vehicle::create(['plate' => '10-AA-001', 'capacity_kg' => 1000, 'capacity_m3' => 5, 'region_id' => $region->id]);
        $v2 = Vehicle::create(['plate' => '10-AA-002', 'capacity_kg' => 1000, 'capacity_m3' => 5, 'region_id' => $region->id]);
        Driver::create(['code' => 'D1', 'name' => 'Driver One', 'default_vehicle_id' => $v1->id]);

        $orders = [];
        foreach (range(1, 4) as $i) {
            Customer::create(['code' => "C{$i}", 'name' => "Shop {$i}", 'lat' => 40.39 + $i / 100, 'lng' => 49.86, 'district' => 'Nəsimi', 'delivery_days' => [1, 3]]);
            [$orders[]] = app(OrderService::class)->upsert([
                'number' => "S407.{$i}",
                'type' => $i === 4 ? 'return' : 'delivery',
                'region_code' => 'LL',
                'salesman_code' => '741',
                'order_date' => today()->toDateString(),
                'customer_code' => "C{$i}",
                'lines' => [['sku' => 'A', 'name' => 'Item', 'quantity' => 2, 'unit_price' => 5, 'weight_kg' => 20, 'boxes' => 1]],
            ], 'manual');
        }

        return [$region, $v1, $v2, $orders];
    }

    private function login(array $roles = ['dispatcher']): void
    {
        $tenant = $this->makeTenant();
        $this->actingAs($this->makeUser($tenant, $roles));
        $this->actAsTenant($tenant);
        Filament::setCurrentPanel('app');
    }

    public function test_orders_are_grouped_onto_vehicles_one_trip_per_vehicle(): void
    {
        $this->login();
        [$region, $v1, $v2, $orders] = $this->seedGroupData();

        $this->get(GroupBuilder::getUrl())->assertOk()->assertSee('qslGroupBuilder')
            ->assertSee('Yükləmə əməliyyatı')->assertSee('Tam bax')->assertDontSee('Manual qruplaşdırma')
            ->assertSee('Xəritə ilə bax')->assertSee('Sahə ilə seç')->assertSee('Tarix aralığı');

        $page = Livewire::test(GroupBuilder::class);

        // The left vehicle list: real vehicle image, default driver and pallet grid for each vehicle.
        $vehicles = collect($page->instance()->bootData()['vehicles'])->keyBy('id');
        $this->assertSame('Driver One', $vehicles[$v1->id]['driver']);
        $this->assertNull($vehicles[$v2->id]['driver']);
        $this->assertStringContainsString('/images/vehicles/', $vehicles[$v1->id]['image']);
        $this->assertCount(4, $vehicles[$v1->id]['box']);
        $this->assertGreaterThan(0, $vehicles[$v1->id]['rows'] * $vehicles[$v1->id]['cols']);
        $pool = $page->instance()->loadOrders(['region_id' => $region->id]);
        $this->assertCount(4, $pool);
        $this->assertSame('return', collect($pool)->firstWhere('number', 'S407.4')['type']);
        $this->assertSame('13', $pool[0]['visit']);
        $this->assertCount(1, $page->instance()->loadOrders(['type' => 'return']));
        $this->assertCount(1, $page->instance()->loadOrders(['document' => '407.2']));
        $this->assertCount(4, $page->instance()->loadOrders(['visit_day' => 3, 'district' => 'Nəsimi']));
        $this->assertCount(0, $page->instance()->loadOrders(['visit_day' => 5]));

        $page->call('save', ['region_id' => $region->id, 'date' => today()->toDateString(), 'reys_no' => 2, 'notes' => 'test'], [
            ['vehicle_id' => $v1->id, 'driver_id' => null, 'order_ids' => [$orders[0]->id, $orders[1]->id]],
            ['vehicle_id' => $v2->id, 'driver_id' => null, 'order_ids' => [$orders[2]->id, $orders[3]->id]],
        ], false)->assertNotified();

        $trips = Trip::query()->with("driver")->orderBy("id")->get();
        $this->assertCount(2, $trips);
        $this->assertSame([$region->id, $region->id], $trips->pluck('region_id')->all());
        $this->assertSame([2, 2], $trips->pluck('reys_no')->all());
        $this->assertSame($v1->id, $trips[0]->vehicle_id);
        $this->assertSame('D1', $trips[0]->driver?->code, 'default driver of the vehicle');
        $this->assertSame(1, $trips[1]->returns_count);
        $this->assertSame(10.0, (float) $trips[1]->total_amount, 'returns are excluded from the amount');
        $this->assertSame(2.0, $trips[1]->total_boxes);
        $this->assertSame(0, Order::query()->where('status', 'new')->count());

        // Orders on a trip are no longer offered.
        $this->assertCount(0, $page->instance()->loadOrders([]));
    }

    public function test_ready_save_requires_driver_and_keeps_draft_otherwise(): void
    {
        $this->login();
        [$region, , $v2, $orders] = $this->seedGroupData();

        Livewire::test(GroupBuilder::class)->call('save', ['region_id' => $region->id, 'date' => today()->toDateString()], [
            ['vehicle_id' => $v2->id, 'driver_id' => null, 'order_ids' => [$orders[0]->id]],
        ], true)->assertNotified();

        $this->assertSame(TripStatus::Draft, Trip::sole()->status, 'v2 has no driver, so it stays draft');

        $driver = Driver::query()->sole();
        Livewire::test(GroupBuilder::class)->call('save', ['region_id' => $region->id, 'date' => today()->toDateString(), 'driver_id' => $driver->id], [
            ['vehicle_id' => $v2->id, 'driver_id' => null, 'order_ids' => [$orders[1]->id]],
        ], true);

        $this->assertSame(TripStatus::Ready, Trip::query()->latest('id')->first()->status);
    }

    public function test_orders_can_be_appended_to_an_existing_group(): void
    {
        $this->login();
        [, $v1, , $orders] = $this->seedGroupData();
        $trip = app(PlanningService::class)->createTrip(today(), Warehouse::sole(), $v1, null, [$orders[0]->id]);

        Livewire::withQueryParams(['add_to' => $trip->id])->test(GroupBuilder::class)
            ->assertSet('addTo', $trip->id)
            ->call('save', [], [['vehicle_id' => $v1->id, 'order_ids' => [$orders[1]->id, $orders[2]->id]]], false);

        $this->assertSame(3, $trip->fresh()->orders_count);
    }

    public function test_viewer_cannot_open_the_builder(): void
    {
        $this->login(['viewer']);
        $this->get(GroupBuilder::getUrl())->assertForbidden();
    }

    public function test_removed_orders_are_logged_and_waybilled_orders_stay_on_ready_trips(): void
    {
        $this->login();
        [, $v1, , $orders] = $this->seedGroupData();
        $planning = app(PlanningService::class);
        $trip = $planning->createTrip(today(), Warehouse::sole(), $v1, Driver::sole(), [$orders[0]->id, $orders[1]->id, $orders[2]->id]);

        $planning->removeOrder($orders[0]->fresh(), 'müştəri imtina etdi');
        $log = TripRemovedOrder::sole();
        $this->assertSame('S407.1', $log->order_number);
        $this->assertSame('draft', $log->trip_status);
        $this->assertSame('new', $orders[0]->fresh()->status->value);

        $planning->markReady($trip->fresh());
        app(OrderService::class)->setWaybills(['S407.2' => 'S306.0001'], 'manual');

        try {
            $planning->removeOrder($orders[1]->fresh());
            $this->fail('waybilled order removed from a ready trip');
        } catch (PlanningException) {
        }
        $planning->removeOrder($orders[2]->fresh());
        $this->assertSame(1, $trip->fresh()->orders_count);
    }

    public function test_trip_pages_show_documents_and_printing_is_counted(): void
    {
        $this->login();
        [$region, $v1, , $orders] = $this->seedGroupData();
        $planning = app(PlanningService::class);
        $trip = $planning->createTrip(today(), Warehouse::sole(), $v1, Driver::sole(), collect($orders)->pluck('id')->all(), null, ['region_id' => $region->id, 'reys_no' => 3]);
        $draft = $planning->createTrip(today(), Warehouse::sole(), $v1, null, []);
        app(OrderService::class)->setWaybills(['S407.1' => 'S306.0042'], 'manual');

        $this->get(\App\Filament\App\Resources\Trips\TripResource::getUrl('index'))->assertOk()->assertSee('Çap gözləyir');
        $this->get(\App\Filament\App\Resources\Trips\TripResource::getUrl('view', ['record' => $trip]))->assertOk()->assertSee('Google Maps');

        Livewire::test(\App\Filament\App\Resources\Trips\RelationManagers\OrdersRelationManager::class, [
            'ownerRecord' => $trip, 'pageClass' => \App\Filament\App\Resources\Trips\Pages\ViewTrip::class,
        ])
            ->assertSee('S306.0042')
            ->assertSee('Qaytarma')
            ->callTableAction('remove', $orders[1]->id, ['note' => 'bağlı idi'])
            ->assertNotified();
        $this->assertSame('bağlı idi', TripRemovedOrder::sole()->note);

        // Search by waybill number finds the trip.
        Livewire::test(\App\Filament\App\Resources\Trips\Pages\ListTrips::class)
            ->searchTable('S306.0042')
            ->assertCanSeeTableRecords([$trip])
            ->assertCanNotSeeTableRecords([$draft]);

        $planning->markReady($trip->fresh());
        $this->get(route('trips.print-batch', ['ids' => $trip->id.','.$draft->id, 'kind' => 'route']))
            ->assertOk()->assertSee('Marşrut vərəqi')->assertSee('S306.0042')->assertDontSee('Yükləmə vərəqi');
        $this->assertSame(1, $trip->fresh()->print_count);
        $this->assertSame(0, $draft->fresh()->print_count, 'drafts are not printed in batch');
    }

    public function test_auto_plan_by_zone_uses_the_zone_vehicles_and_drivers(): void
    {
        $this->login();
        [, $v1, $v2, $orders] = $this->seedGroupData();
        $zone = Zone::create(['code' => 'Z', 'name' => 'Zone', 'polygon' => ['type' => 'Polygon', 'coordinates' => [[[49.8, 40.3], [49.9, 40.3], [49.9, 40.5], [49.8, 40.5], [49.8, 40.3]]]]]);
        $zone->vehicles()->attach($v2->id);
        $driver = Driver::create(['code' => 'D2', 'name' => 'Zone driver']);
        $zone->drivers()->attach($driver->id);
        Order::query()->whereIn('id', [$orders[0]->id, $orders[1]->id])->update(['zone_id' => $zone->id]);

        $result = app(PlanningService::class)->autoPlanByZones(today(), Warehouse::sole(), collect($orders)->pluck('id')->all());

        $this->assertCount(1, $result['trips']);
        $this->assertSame($v2->id, $result['trips'][0]->vehicle_id);
        $this->assertSame($driver->id, $result['trips'][0]->driver_id);
        $this->assertCount(2, $result['unassigned'], 'orders without a zone vehicle stay in the pool');
    }

    public function test_driver_can_reoptimize_open_stops_from_current_position(): void
    {
        $this->login();
        [, $v1, , $orders] = $this->seedGroupData();
        $planning = app(PlanningService::class);
        $trip = $planning->createTrip(today(), Warehouse::sole(), $v1, Driver::sole(), collect($orders)->take(3)->pluck('id')->all());
        $planning->markReady($trip->fresh());

        // Standing next to the farthest customer (C3) it must come first.
        $result = $planning->reoptimizeFrom($trip->fresh(), 40.43, 49.86);

        $this->assertTrue($result['changed']);
        $this->assertSame('C3', $trip->fresh()->stops()->with('customer')->first()->customer->code);
    }
}
