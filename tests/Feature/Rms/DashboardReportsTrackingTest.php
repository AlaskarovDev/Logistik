<?php

namespace Tests\Feature\Rms;

use App\Filament\App\Pages\RmsReports;
use App\Filament\App\Widgets\ActiveTripsTable;
use App\Filament\App\Widgets\DeliveryPerformanceChart;
use App\Filament\App\Widgets\FailureReasonsChart;
use App\Filament\App\Widgets\OperationsOverview;
use App\Models\Customer;
use App\Models\Driver;
use App\Models\Tenant;
use App\Models\Trip;
use App\Models\Vehicle;
use App\Models\Warehouse;
use App\Services\Delivery\DeliveryService;
use App\Services\Orders\OrderService;
use App\Services\Routing\PlanningService;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Tests\TestCase;

class DashboardReportsTrackingTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['integrations.routing.vroom_url' => null, 'integrations.routing.osrm_url' => null]);
    }

    /** Trip with $stops customers; the tenant stays active afterwards. */
    private function trip(Tenant $tenant, int $stops = 3, ?Carbon $date = null, bool $start = true): Trip
    {
        $this->actAsTenant($tenant);
        $date ??= today();
        $warehouse = Warehouse::create(['code' => 'W'.Str::random(4), 'name' => 'Depot', 'lat' => 40.38, 'lng' => 49.85]);
        $driver = Driver::create(['code' => 'D'.Str::random(4), 'name' => 'Elçin Məmmədov']);
        $vehicle = Vehicle::create(['plate' => '10-AB-'.str_pad((string) (Vehicle::query()->withoutGlobalScopes()->count() + 1), 3, '0', STR_PAD_LEFT)]);

        $ids = [];
        foreach (range(1, $stops) as $i) {
            $code = 'C'.$i.Str::random(3);
            Customer::create(['code' => $code, 'name' => "Market {$i}", 'lat' => 40.39 + $i / 100, 'lng' => 49.86,
                'address' => 'Gizli küçə 5', 'phone' => '+994551112233']);
            $ids[] = app(OrderService::class)->upsert(['customer_code' => $code, 'delivery_date' => $date->toDateString(),
                'lines' => [['sku' => 'A', 'name' => 'Su', 'quantity' => 1, 'unit_price' => 2]]], 'erp')[0]->id;
        }

        $planning = app(PlanningService::class);
        $trip = $planning->createTrip($date, $warehouse, $vehicle, $driver, $ids);
        $planning->markReady($trip);
        if ($start) {
            $planning->start($trip->fresh());
        }

        return $trip->fresh();
    }

    private function deliver(Trip $trip, int $sequence, string $outcome, ?string $reason = null): void
    {
        $stop = $trip->stops()->where('sequence', $sequence)->with('orders')->first();
        app(DeliveryService::class)->complete($stop, $trip->driver, [
            'client_uuid' => (string) Str::uuid(),
            'lat' => $stop->lat, 'lng' => $stop->lng,
            'orders' => $stop->orders->map(fn ($o) => ['order_id' => $o->id, 'outcome' => $outcome, 'reason_code' => $reason])->all(),
        ]);
    }

    public function test_dashboard_widgets_render_and_respect_permissions(): void
    {
        $tenant = $this->makeTenant();
        $trip = $this->trip($tenant);
        $this->deliver($trip, 1, 'delivered');
        $this->deliver($trip, 2, 'failed', 'CLOSED');

        $this->actingAs($this->makeUser($tenant));
        Filament::setCurrentPanel('app');
        $this->get('/app')->assertOk()->assertSee('Bu günün sifarişləri');

        foreach ([OperationsOverview::class, DeliveryPerformanceChart::class, FailureReasonsChart::class, ActiveTripsTable::class] as $widget) {
            $this->assertTrue($widget::canView(), $widget);
            Livewire::test($widget)->assertSuccessful();
        }
        Livewire::test(ActiveTripsTable::class)->assertSee($trip->number);
    }

    public function test_warehouse_worker_does_not_see_rms_widgets(): void
    {
        $tenant = $this->makeTenant();
        $this->actingAs($this->makeUser($tenant, ['warehouse_worker']));
        $this->actAsTenant($tenant);

        $this->assertFalse(OperationsOverview::canView());
        $this->assertFalse(FailureReasonsChart::canView());
        $this->assertFalse(ActiveTripsTable::canView());
        $this->get(RmsReports::getUrl(panel: 'app'))->assertForbidden();
    }

    public function test_reports_compute_driver_rates_and_export(): void
    {
        $tenant = $this->makeTenant();
        $trip = $this->trip($tenant);
        $this->deliver($trip, 1, 'delivered');
        $this->deliver($trip, 2, 'failed', 'CLOSED');

        $this->actingAs($this->makeUser($tenant));
        Filament::setCurrentPanel('app');

        $this->get(RmsReports::getUrl())->assertOk();
        $page = Livewire::test(RmsReports::class);
        $row = $page->instance()->driverPerformance()->first();
        $this->assertSame('Elçin Məmmədov', $row['driver']);
        $this->assertSame(3, $row['stops']);
        $this->assertEquals(33.3, $row['delivered_pct']);
        $this->assertEquals(33.3, $row['failed_pct']);
        $this->assertSame(1, $page->instance()->customerIssues()->count());

        $page->assertSee('33.3%')->call('exportDrivers')->assertFileDownloaded();
    }

    public function test_tracking_page_shows_status_without_private_data(): void
    {
        $tenant = $this->makeTenant(attributes: ['name' => 'Bravo Distribution']);
        $trip = $this->trip($tenant, 3, start: false);
        $stop = $trip->stops()->where('sequence', 3)->first();
        $this->actAsTenant(null);

        $this->get(route('track', $stop->tracking_token))
            ->assertOk()
            ->assertHeader('Referrer-Policy', 'no-referrer')
            ->assertSee('Bravo Distribution')->assertSee('Market 3')->assertSee('Hazırlanır')
            ->assertSee('Elçin')->assertDontSee('Məmmədov')
            ->assertDontSee('Gizli küçə')->assertDontSee('+994551112233')
            ->assertDontSee('Market 1')
            ->assertDontSee('id="map"', false);

        $this->get('/t/'.str_repeat('x', 32))->assertNotFound();
        $this->get('/t/bad!token')->assertNotFound();
    }

    public function test_map_shows_destination_and_recent_courier_position(): void
    {
        $tenant = $this->makeTenant();
        $trip = $this->trip($tenant, 5);
        $trip->driver->forceFill(['last_lat' => 40.395, 'last_lng' => 49.86, 'last_seen_at' => now()->subMinutes(25)])->save();
        $far = $trip->stops()->where('sequence', 5)->first();
        $this->actAsTenant(null);

        $this->get(route('track', $far->tracking_token))->assertOk()
            ->assertSee('id="map"', false)->assertSee('4 dayanacaq qalıb')->assertSee('25 dəq əvvəl');

        // Courier offline for hours: the destination is still on the map, the position is not.
        $this->actAsTenant($tenant);
        $trip->driver->forceFill(['last_seen_at' => now()->subHours(4)])->save();
        $this->actAsTenant(null);
        $this->get(route('track', $far->tracking_token))->assertOk()
            ->assertSee('id="map"', false)->assertSee('Kuryerin mövqeyi hələ məlum deyil');
    }

    public function test_live_tracking_filters(): void
    {
        $tenant = $this->makeTenant();
        $a = $this->trip($tenant, 1);
        $b = $this->trip($tenant, 1, start: false);
        $this->actingAs($this->makeUser($tenant, ['dispatcher']));
        \Filament\Facades\Filament::setCurrentPanel('app');

        $page = Livewire::test(\App\Filament\App\Pages\LiveTracking::class);
        $this->assertCount(2, $page->instance()->activeTrips());
        $page->set('status', 'in_progress');
        $this->assertSame([$a->id], $page->instance()->activeTrips()->pluck('id')->all());
        $page->set('status', '')->set('driverId', $b->driver_id);
        $this->assertSame([$b->id], $page->instance()->activeTrips()->pluck('id')->all());
        $page->call('resetFilters')->set('search', $a->number);
        $this->assertSame([$a->id], $page->instance()->activeTrips()->pluck('id')->all());
    }

    public function test_tracking_link_expires_and_is_tenant_bound(): void
    {
        $a = $this->makeTenant(attributes: ['name' => 'Alpha MMC']);
        $old = $this->trip($a, 1, today()->subDays(5), start: false);
        $oldStop = $old->stops()->first();

        $b = $this->makeTenant(attributes: ['name' => 'Beta MMC']);
        $tripB = $this->trip($b, 1, start: false);
        $stopB = $tripB->stops()->first();
        $this->actAsTenant(null);

        $this->get(route('track', $oldStop->tracking_token))->assertOk()->assertSee('Link müddəti bitib')->assertDontSee('Market 1');
        $this->get(route('track', $stopB->tracking_token))->assertOk()->assertSee('Beta MMC')->assertDontSee('Alpha MMC');
    }
}
