<?php

namespace Tests\Feature\Rms;

use App\Filament\App\Pages\LiveTracking;
use App\Filament\App\Pages\PlanningBoard;
use App\Filament\App\Resources\Trips\TripResource;
use App\Filament\App\Resources\Zones\Pages\CreateZone;
use App\Filament\App\Resources\Zones\ZoneResource;
use App\Models\Customer;
use App\Models\Order;
use App\Models\Trip;
use App\Models\Vehicle;
use App\Models\Warehouse;
use App\Models\Zone;
use App\Services\Orders\OrderService;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class RmsPagesTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['integrations.routing.vroom_url' => null, 'integrations.routing.osrm_url' => null]);
    }

    private function seedDay(): array
    {
        $warehouse = Warehouse::create(['code' => 'W', 'name' => 'Depot', 'lat' => 40.38, 'lng' => 49.85]);
        $vehicle = Vehicle::create(['plate' => '90-XX-001', 'capacity_kg' => 2000, 'capacity_m3' => 10]);
        foreach (range(1, 3) as $i) {
            Customer::create(['code' => "C{$i}", 'name' => "Shop {$i}", 'lat' => 40.39 + $i / 100, 'lng' => 49.86]);
            app(OrderService::class)->upsert([
                'customer_code' => "C{$i}", 'delivery_date' => now()->addDay()->toDateString(),
                'lines' => [['sku' => 'A', 'name' => 'Item', 'quantity' => 2, 'unit_price' => 5, 'weight_kg' => 20]],
            ], 'manual');
        }

        return [$warehouse, $vehicle];
    }

    public function test_dispatcher_plans_from_the_board_and_opens_trip_pages(): void
    {
        $tenant = $this->makeTenant();
        $user = $this->makeUser($tenant, ['dispatcher']);
        $this->actingAs($user);
        $this->actAsTenant($tenant);
        Filament::setCurrentPanel('app');
        [$warehouse] = $this->seedDay();

        $this->get(PlanningBoard::getUrl())->assertOk()->assertSee('Shop 1');

        Livewire::test(PlanningBoard::class)
            ->assertSet('warehouseId', $warehouse->id)
            ->call('autoPlan')
            ->assertNotified();

        $trip = Trip::sole();
        $this->assertSame(3, $trip->stops_count);
        $this->assertSame(3, Order::query()->where('status', 'planned')->count());

        $this->get(TripResource::getUrl('index'))->assertOk()->assertSee($trip->number);
        $this->get(TripResource::getUrl('view', ['record' => $trip]))->assertOk()->assertSee('Shop 2');
        $this->get(route('trips.print', $trip))->assertOk()->assertSee('Yükləmə vərəqi');
        $this->get(LiveTracking::getUrl())->assertOk();
    }

    public function test_driver_role_cannot_open_planning(): void
    {
        $tenant = $this->makeTenant();
        $this->actingAs($this->makeUser($tenant, ['driver']));

        $this->get(PlanningBoard::getUrl(panel: 'app'))->assertForbidden();
        $this->get(TripResource::getUrl('index', panel: 'app'))->assertForbidden();
    }

    public function test_trip_of_another_tenant_cannot_be_printed(): void
    {
        $a = $this->makeTenant();
        $b = $this->makeTenant();
        $this->actAsTenant($b);
        $warehouse = Warehouse::create(['code' => 'W', 'name' => 'B depot']);
        $trip = app(\App\Services\Routing\PlanningService::class)->createTrip(now(), $warehouse, null, null);

        $this->actingAs($this->makeUser($a));
        $this->get(route('trips.print', $trip))->assertNotFound();
    }

    public function test_zone_polygon_assigns_customers(): void
    {
        $tenant = $this->makeTenant();
        $this->actingAs($this->makeUser($tenant));
        $this->actAsTenant($tenant);
        Filament::setCurrentPanel('app');

        $inside = Customer::create(['code' => 'IN', 'name' => 'Inside', 'lat' => 40.40, 'lng' => 49.85]);
        $outside = Customer::create(['code' => 'OUT', 'name' => 'Outside', 'lat' => 41.0, 'lng' => 49.0]);

        $this->get(ZoneResource::getUrl('create'))->assertOk();

        Livewire::test(CreateZone::class)
            ->fillForm([
                'code' => 'NRM', 'name' => 'Nərimanov', 'color' => '#ff0000', 'is_active' => true, 'priority' => 0,
                'polygon' => ['type' => 'Polygon', 'coordinates' => [[[49.80, 40.35], [49.90, 40.35], [49.90, 40.45], [49.80, 40.45], [49.80, 40.35]]]],
            ])
            ->call('create')
            ->assertHasNoFormErrors();

        $zone = Zone::sole();
        $this->assertSame($zone->id, $inside->fresh()->zone_id);
        $this->assertNull($outside->fresh()->zone_id);

        // New customers get the zone from their coordinates automatically.
        $this->assertSame($zone->id, Customer::create(['code' => 'N', 'name' => 'New', 'lat' => 40.41, 'lng' => 49.86])->zone_id);
    }

    public function test_list_tabs_and_filters_execute(): void
    {
        $tenant = $this->makeTenant();
        $this->actingAs($this->makeUser($tenant));
        $this->actAsTenant($tenant);
        Filament::setCurrentPanel('app');
        $this->seedDay();

        foreach (['all', 'pool', 'active', 'done', 'cancelled'] as $tab) {
            Livewire::test(\App\Filament\App\Resources\Orders\Pages\ListOrders::class)
                ->set('activeTab', $tab)
                ->filterTable('delivery_date', ['from' => now()->toDateString(), 'until' => now()->addDays(2)->toDateString()])
                ->assertSuccessful();
        }
        foreach (['today', 'upcoming', 'active', 'all'] as $tab) {
            Livewire::test(\App\Filament\App\Resources\Trips\Pages\ListTrips::class)
                ->set('activeTab', $tab)
                ->filterTable('planned_date', ['date' => now()->toDateString()])
                ->assertSuccessful();
        }
        Livewire::test(\App\Filament\App\Resources\Customers\Pages\ListCustomers::class)
            ->filterTable('has_location', true)->assertCanSeeTableRecords(Customer::all())
            ->filterTable('has_location', false)->assertCountTableRecords(0);
    }
}
