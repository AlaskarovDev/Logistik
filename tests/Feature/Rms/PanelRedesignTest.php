<?php

namespace Tests\Feature\Rms;

use App\Enums\OrderStatus;
use App\Filament\App\Pages\DriverRoster;
use App\Filament\App\Pages\LiveTracking;
use App\Filament\App\Pages\LoadPlanBoard;
use App\Models\Customer;
use App\Models\Driver;
use App\Models\Tenant;
use App\Models\Trip;
use App\Models\Vehicle;
use App\Models\Warehouse;
use App\Services\Orders\OrderService;
use App\Services\Routing\PlanningService;
use App\Support\Rms\LoadPlan;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Tests\TestCase;

/** Dispatcher, driver roster and load plan pages (panel redesign). */
class PanelRedesignTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['integrations.routing.vroom_url' => null, 'integrations.routing.osrm_url' => null]);
    }

    /** @param  list<float>  $weights  one order (and stop) per weight */
    private function trip(Tenant $tenant, array $weights, array $vehicle = [], bool $start = true): Trip
    {
        $this->actAsTenant($tenant);
        $warehouse = Warehouse::create(['code' => 'W'.Str::random(4), 'name' => 'Depot', 'lat' => 40.38, 'lng' => 49.85]);
        $driver = Driver::create(['code' => 'D'.Str::random(4), 'name' => 'Rəşad Məmmədov']);
        $vehicle = Vehicle::create(['plate' => '10-QS-'.rand(100, 999), 'type' => 'truck', ...$vehicle]);

        $ids = [];
        foreach ($weights as $i => $kg) {
            $code = 'C'.$i.Str::random(3);
            Customer::create(['code' => $code, 'name' => 'Market '.($i + 1), 'lat' => 40.39 + $i / 100, 'lng' => 49.86]);
            $ids[] = app(OrderService::class)->upsert(['customer_code' => $code, 'delivery_date' => today()->toDateString(),
                'lines' => [['sku' => 'A', 'name' => 'Su', 'quantity' => 1, 'unit_price' => 2, 'weight_kg' => $kg]]], 'erp')[0]->id;
        }

        $planning = app(PlanningService::class);
        $trip = $planning->createTrip(today(), $warehouse, $vehicle, $driver, $ids);
        $planning->markReady($trip);
        if ($start) {
            $planning->start($trip->fresh());
        }

        return $trip->fresh();
    }

    public function test_load_plan_places_orders_lifo_and_sizes_them_by_weight(): void
    {
        $tenant = $this->makeTenant();
        // 6 pallets of 200 kg each: a 450 kg order needs 3 places.
        $trip = $this->trip($tenant, [100, 450, 150], ['capacity_pallets' => 6, 'capacity_kg' => 1200], start: false);

        $plan = LoadPlan::build($trip);

        $this->assertSame(2, $plan['rows']);
        $this->assertSame(3, $plan['cols']);
        $this->assertCount(6, $plan['slots']);
        $maxSeq = $trip->stops->max('sequence');
        // The last stop's goods are loaded first, at the front (A1).
        $this->assertSame('A1', $plan['slots'][0]['id']);
        $this->assertSame($maxSeq, $plan['slots'][0]['stop']);
        $this->assertSame([$maxSeq, $maxSeq - 1, 1], collect($plan['orders'])->pluck('stop')->unique()->values()->all());
        $heavy = collect($plan['orders'])->firstWhere('kg', 450.0);
        $this->assertCount(3, $heavy['slots']);
        $this->assertSame(5, $plan['used']);
        $this->assertSame(83, $plan['fill']);
        $this->assertSame([], $plan['overflow']);
        $this->assertFalse($plan['overweight']);
        $this->assertSame('planned', $plan['orders'][0]['state']);
    }

    public function test_load_plan_reports_overflow_overweight_and_wms_states(): void
    {
        // This company lets overloaded trips through; the plan still has to show it.
        $tenant = $this->makeTenant(attributes: ['settings' => ['planning' => ['check_capacity' => false]]]);
        $trip = $this->trip($tenant, [300, 300, 300], ['capacity_pallets' => 2, 'capacity_kg' => 500], start: false);

        $plan = LoadPlan::build($trip);
        $this->assertCount(2, $plan['overflow']);
        $this->assertTrue($plan['overweight']);

        $this->assertSame('loaded', LoadPlan::state(OrderStatus::Loaded));
        $this->assertSame('picked', LoadPlan::state(OrderStatus::Picked));
        $this->assertSame('gone', LoadPlan::state(OrderStatus::Delivered));
        $this->assertSame('planned', LoadPlan::state(OrderStatus::Planned));
    }

    public function test_load_plan_falls_back_to_type_defaults_without_capacity(): void
    {
        $tenant = $this->makeTenant();
        $trip = $this->trip($tenant, [10], ['type' => 'van'], start: false);

        $plan = LoadPlan::build($trip);
        $this->assertSame(LoadPlan::DEFAULT_PALLETS['van'], $plan['pallets']);
        $this->assertSame(1, $plan['used']);
    }

    public function test_pages_render_for_a_dispatcher(): void
    {
        $tenant = $this->makeTenant();
        $trip = $this->trip($tenant, [100, 200], ['capacity_pallets' => 12, 'capacity_kg' => 3000]);
        $this->actingAs($this->makeUser($tenant, ['dispatcher']));
        Filament::setCurrentPanel('app');

        $this->get(LoadPlanBoard::getUrl(['trip' => $trip->id]))->assertOk()
            ->assertSee($trip->vehicle->plate)->assertSee('A1')->assertSee($trip->orders()->first()->number);
        $this->get(DriverRoster::getUrl())->assertOk()->assertSee('Rəşad Məmmədov')->assertSee($trip->number);
        $this->get(LiveTracking::getUrl())->assertOk()->assertSee($trip->vehicle->plate)->assertSee('Dispetçer');
    }

    public function test_dispatcher_selects_a_trip_and_the_map_follows(): void
    {
        $tenant = $this->makeTenant();
        $a = $this->trip($tenant, [100, 100]);
        $b = $this->trip($tenant, [50], start: false);
        $this->actingAs($this->makeUser($tenant, ['dispatcher']));
        Filament::setCurrentPanel('app');

        $page = Livewire::test(LiveTracking::class);
        // Nothing chosen yet: the in-progress trip is shown.
        $this->assertSame($a->id, $page->instance()->mapData()['selected']);

        $page->call('selectTrip', $b->id)->assertSet('selectedTripId', $b->id)->assertDispatched('live-map');
        $data = $page->instance()->mapData();
        $this->assertSame($b->id, $data['selected']);
        $this->assertTrue(collect($data['routes'])->firstWhere('id', $a->id)['selected'] === false);

        $summary = $page->instance()->tripSummary($a->fresh(['stops']));
        $this->assertSame(0, $summary['done']);
        $this->assertSame(2, $summary['total']);
        $this->assertSame('go', $summary['state']);
    }

    public function test_roster_filters_by_state_and_search(): void
    {
        $tenant = $this->makeTenant();
        $go = $this->trip($tenant, [100]);
        $ready = $this->trip($tenant, [100], start: false);
        Driver::create(['code' => 'IDLE1', 'name' => 'Boş Sürücü']);
        $this->actingAs($this->makeUser($tenant, ['dispatcher']));
        Filament::setCurrentPanel('app');

        $page = Livewire::test(DriverRoster::class);
        $rows = fn () => $page->instance()->visibleRows($page->instance()->rows());
        $this->assertCount(3, $rows());
        $page->call('setFilter', 'go');
        $this->assertSame([$go->driver_id], $rows()->pluck('driver.id')->all());
        $page->call('setFilter', 'idle');
        $this->assertSame(['Boş Sürücü'], $rows()->pluck('driver.name')->all());
        $page->call('setFilter', 'all')->set('search', $ready->number);
        $this->assertSame([$ready->driver_id], $rows()->pluck('driver.id')->all());
        $page->call('setFilter', 'bogus')->assertSet('filter', 'all');
    }

    public function test_pages_require_permissions(): void
    {
        $a = $this->makeTenant();
        $tripA = $this->trip($a, [100]);

        Filament::setCurrentPanel('app');
        $this->actingAs($this->makeUser($a, ['warehouse_worker']));
        $this->get(LoadPlanBoard::getUrl(['trip' => $tripA->id]))->assertForbidden();
        $this->get(DriverRoster::getUrl())->assertForbidden();
    }

    public function test_load_plan_ignores_another_tenants_trip(): void
    {
        $a = $this->makeTenant();
        $tripA = $this->trip($a, [100]);
        $b = $this->makeTenant();
        $tripB = $this->trip($b, [100]);
        $plateB = $tripB->vehicle->plate;

        $this->actAsTenant($a);
        Filament::setCurrentPanel('app');
        $this->actingAs($this->makeUser($a, ['dispatcher']));
        // Another company's trip id is ignored: the page falls back to this tenant's own trip.
        $this->get(LoadPlanBoard::getUrl(['trip' => $tripB->id]))->assertOk()
            ->assertSee($tripA->vehicle->plate)->assertDontSee($plateB);
    }

    public function test_balanced_mode_centres_the_load_and_eases_the_front_axle(): void
    {
        $tenant = $this->makeTenant();
        // 12 places (3 rows x 4 columns); 300 kg needs 2 places at 200 kg each: 6 places, two columns.
        $trip = $this->trip($tenant, [300, 300, 300], ['capacity_pallets' => 12, 'capacity_kg' => 2400], start: false);

        $lifo = LoadPlan::build($trip);
        $balanced = LoadPlan::build($trip, LoadPlan::MODE_BALANCED);

        $this->assertSame(1, collect($lifo['slots'])->firstWhere('state', 'planned')['col']);
        $this->assertSame(2, collect($balanced['slots'])->firstWhere('state', 'planned')['col']);
        $this->assertSame(1, $balanced['shift']);
        // Same LIFO order of stops, only shifted towards the axles.
        $this->assertSame(collect($lifo['orders'])->pluck('stop')->all(), collect($balanced['orders'])->pluck('stop')->all());

        $axle = fn (array $plan, string $key) => collect($plan['axles'])->firstWhere('key', $key);
        $this->assertLessThan($axle($lifo, 'front')['kg'], $axle($balanced, 'front')['kg']);
        $this->assertGreaterThan($axle($lifo, 'cg')['pct'], $axle($balanced, 'cg')['pct']);
        $this->assertSame(900.0, (float) $axle($lifo, 'cg')['kg']);
        $this->assertSame(['loaded' => 0, 'staged' => 0, 'remaining' => 3, 'gone' => 0], $lifo['counts']);
        $this->assertCount(4, $lifo['columns']);
        $this->assertCount(3, $lifo['columns'][0]['stack']);
    }

    public function test_load_planner_page_toggles_mode_tabs_and_vehicles(): void
    {
        $tenant = $this->makeTenant();
        $a = $this->trip($tenant, [100, 200], ['capacity_pallets' => 12, 'capacity_kg' => 3000]);
        $b = $this->trip($tenant, [50], start: false);
        $this->actingAs($this->makeUser($tenant, ['dispatcher']));
        Filament::setCurrentPanel('app');

        $page = Livewire::test(LoadPlanBoard::class, ['tripId' => $a->id])
            ->assertSee('Maşının yandan görünüşü', false)->assertSee('Ön ox')->assertSee('Ox yükü')->assertSee('Yük manifesti')
            ->call('toggleMode')->assertSet('mode', LoadPlan::MODE_BALANCED)->assertSee('Optimallaşdırılıb')
            ->call('toggleMode')->assertSet('mode', LoadPlan::MODE_LIFO)
            ->call('setManifestTab', 'loaded')->assertSet('manifestTab', 'loaded')
            ->call('setManifestTab', 'nope')->assertSet('manifestTab', 'all')
            ->call('selectTrip', $b->id)->assertSet('tripId', $b->id)->assertSee($b->vehicle->plate);

        $cards = $page->instance()->vehicleCards($page->instance()->trips());
        $this->assertSame('active', $cards->firstWhere('trip.id', $a->id)['stage']);
        $this->assertSame('waiting', $cards->firstWhere('trip.id', $b->id)['stage']);
        $page->call('setVehicleTab', 'active');
        $this->assertSame([$a->id], $page->instance()->filterCards($cards)->pluck('trip.id')->all());
        $page->call('setVehicleTab', 'all')->set('vehicleSearch', $b->vehicle->plate);
        $this->assertSame([$b->id], $page->instance()->filterCards($cards)->pluck('trip.id')->all());
    }
}
