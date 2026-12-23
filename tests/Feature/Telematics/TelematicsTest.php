<?php

namespace Tests\Feature\Telematics;

use App\Filament\App\Pages\LiveTracking;
use App\Filament\App\Resources\TrackerConnections\Pages\CreateTrackerConnection;
use App\Filament\App\Resources\TrackerConnections\TrackerConnectionResource;
use App\Filament\App\Resources\Trips\TripResource;
use App\Filament\App\Resources\Vehicles\VehicleResource;
use App\Models\ApiClient;
use App\Models\Customer;
use App\Models\Driver;
use App\Models\Tenant;
use App\Models\TrackerConnection;
use App\Models\Trip;
use App\Models\Vehicle;
use App\Models\VehiclePosition;
use App\Models\Warehouse;
use App\Services\Orders\OrderService;
use App\Services\Routing\PlanningService;
use App\Services\Telematics\TelemetryService;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;
use Tests\TestCase;

class TelematicsTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $tenant;

    protected function setUp(): void
    {
        parent::setUp();
        config(['integrations.routing.vroom_url' => null, 'integrations.routing.osrm_url' => null, 'integrations.allow_private_webhooks' => true]);
        $this->travelTo(now()->startOfMinute());
        $this->tenant = $this->makeTenant()->refresh();
        $this->actAsTenant($this->tenant);
    }

    private function key(array $scopes = ['telemetry:write']): array
    {
        $client = new ApiClient(['name' => 'GPS', 'scopes' => $scopes]);
        $key = $client->issueKey();
        $client->save();

        return ['X-Api-Key' => $key];
    }

    private function trip(Vehicle $vehicle): Trip
    {
        $warehouse = Warehouse::create(['code' => 'W', 'name' => 'Depot', 'lat' => 40.38, 'lng' => 49.85]);
        Customer::create(['code' => 'A', 'name' => 'Market', 'lat' => 40.41, 'lng' => 49.86]);
        $order = app(OrderService::class)->upsert(['customer_code' => 'A', 'lines' => [['name' => 'Su', 'quantity' => 1]]], 'manual')[0];
        $planning = app(PlanningService::class);
        $trip = $planning->createTrip(today(), $warehouse, $vehicle, Driver::create(['code' => 'D', 'name' => 'Elçin Məmmədov']), [$order->id]);
        $planning->markReady($trip);

        return $planning->start($trip);
    }

    private function temp(Vehicle $vehicle, float $t, int $minute): void
    {
        app(TelemetryService::class)->record([['tracker_id' => $vehicle->plate, 'lat' => 40.4, 'lng' => 49.86, 'temperature_c' => $t, 'recorded_at' => now()->subHour()->addMinutes($minute)]]);
    }

    public function test_api_stores_positions_once_and_matches_tracker_id_or_plate(): void
    {
        $byId = Vehicle::create(['plate' => '10-AA-001', 'gps_tracker_id' => '867530912345678']);
        $byPlate = Vehicle::create(['plate' => '10-BB-002']);
        $at = now()->subMinutes(2);
        $body = ['points' => [
            ['tracker_id' => '867530912345678', 'lat' => 40.40, 'lng' => 49.86, 'speed_kmh' => 42.4, 'heading' => 90, 'recorded_at' => $at->toIso8601String()],
            ['tracker_id' => '867530912345678', 'lat' => 40.39, 'lng' => 49.86, 'recorded_at' => $at->copy()->subMinute()->toIso8601String()],
            ['tracker_id' => '10bb002', 'lat' => 40.50, 'lng' => 49.90, 'recorded_at' => $at->toIso8601String()],
            ['tracker_id' => 'XXX', 'lat' => 40.50, 'lng' => 49.90, 'recorded_at' => $at->toIso8601String()],
        ]];
        $headers = $this->key();
        $this->postJson('/api/v1/telemetry', $body, $headers)->assertOk()->assertExactJson(['data' => ['stored' => 3, 'unknown' => ['XXX']]]);
        $this->postJson('/api/v1/telemetry', $body, $headers)->assertOk()->assertJsonPath('data.stored', 0);

        $byId->refresh();
        $this->assertSame([40.40, 42.4, true], [$byId->last_lat, $byId->last_speed_kmh, $byId->last_seen_at->equalTo($at)], 'the newest point wins');
        $this->assertSame(40.50, $byPlate->refresh()->last_lat);
        $this->assertSame(3, VehiclePosition::count());

        // A device with a wrong clock is ignored.
        $this->postJson('/api/v1/telemetry', ['points' => [['tracker_id' => '10-BB-002', 'lat' => 41, 'lng' => 49, 'recorded_at' => now()->addDay()->toIso8601String()]]], $headers)
            ->assertJsonPath('data.stored', 0);
        $this->assertSame(40.50, $byPlate->refresh()->last_lat);
    }

    public function test_traccar_forward_and_access_rules(): void
    {
        $vehicle = Vehicle::create(['plate' => '10-AA-001', 'gps_tracker_id' => 'imei-1']);
        $this->postJson('/api/v1/telemetry', [
            'device' => ['id' => 5, 'uniqueId' => 'imei-1', 'name' => 'Fura'],
            'position' => ['latitude' => 40.4, 'longitude' => 49.8, 'speed' => 10, 'course' => 180, 'fixTime' => now()->utc()->format('Y-m-d\TH:i:s.vP'), 'attributes' => ['temp1' => -18.2]],
        ], $this->key())->assertOk()->assertJsonPath('data.stored', 1);
        $this->assertSame([18.5, -18.2], [$vehicle->refresh()->last_speed_kmh, $vehicle->last_temp_c]);
        $this->assertTrue($vehicle->last_seen_at->equalTo(now()));

        $this->postJson('/api/v1/telemetry', ['points' => []], $this->key(['orders:read']))->assertForbidden();
        $this->postJson('/api/v1/telemetry', ['points' => []])->assertUnauthorized();
        $this->postJson('/api/v1/telemetry', ['points' => [['tracker_id' => 'imei-1']]], $this->key())->assertUnprocessable();
    }

    public function test_temperature_alert_is_sent_once_per_breach(): void
    {
        $admin = $this->makeUser($this->tenant);
        $vehicle = Vehicle::create(['plate' => '10-AA-001', 'is_refrigerated' => true, 'temp_min_c' => 2, 'temp_max_c' => 6]);
        $alerts = fn () => $admin->notifications()->count();

        $this->temp($vehicle, 4, 0);
        $this->temp($vehicle, 9, 5);   // door open
        $this->temp($vehicle, 5, 9);   // closed again
        $this->temp($vehicle, 8, 20);
        $this->temp($vehicle, 8.5, 25);
        $this->assertSame(0, $alerts());
        $this->temp($vehicle, 9, 31);
        $this->temp($vehicle, 10, 40);
        $this->assertSame(1, $alerts());
        $this->assertStringContainsString('10-AA-001', $admin->notifications()->first()->data['title']);
        $this->temp($vehicle, 85, 41);
        $this->temp($vehicle, 850, 42); // disconnected sensor
        $this->assertSame(85.0, $vehicle->refresh()->last_temp_c);
        $this->temp($vehicle, 4, 45);
        $this->temp($vehicle, 1, 46);
        $this->temp($vehicle, 1, 57);
        $this->assertSame(2, $alerts());
    }

    public function test_tracker_feeds_the_live_map_the_customer_page_and_the_trip(): void
    {
        $vehicle = Vehicle::create(['plate' => '10-AA-001', 'is_refrigerated' => true, 'temp_max_c' => 6]);
        $idle = Vehicle::create(['plate' => '99-ZZ-999']);
        $trip = $this->trip($vehicle);
        app(TelemetryService::class)->record([
            ['tracker_id' => '10-AA-001', 'lat' => 40.39, 'lng' => 49.855, 'temperature_c' => 3, 'recorded_at' => now()->subMinutes(5)],
            ['tracker_id' => '10-AA-001', 'lat' => 40.395, 'lng' => 49.856, 'temperature_c' => 7.5, 'recorded_at' => now()->subMinute()],
            ['tracker_id' => '99-ZZ-999', 'lat' => 40.1, 'lng' => 49.1, 'recorded_at' => now()->subMinute()],
        ]);
        $this->assertSame($trip->id, VehiclePosition::where('vehicle_id', $vehicle->id)->first()->trip_id);

        $this->actingAs($this->makeUser($this->tenant));
        Filament::setCurrentPanel('app');
        $map = Livewire::test(LiveTracking::class)->instance()->mapData();
        $this->assertCount(2, $map['drivers']);
        $this->assertSame([40.395, true, '7.5 °C', true, 2], [$map['drivers'][0]['lat'], $map['drivers'][0]['online'], $map['drivers'][0]['temp']['text'], $map['drivers'][0]['temp']['bad'], count($map['drivers'][0]['track'])]);
        $this->assertSame('99-ZZ-999', $map['drivers'][1]['plate']);

        // The phone reports later and from far away: it leads, with a warning.
        $trip->driver->forceFill(['last_lat' => 40.50, 'last_lng' => 49.90, 'last_seen_at' => now()])->save();
        $map = Livewire::test(LiveTracking::class)->instance()->mapData();
        $this->assertSame(40.50, $map['drivers'][0]['lat']);
        $this->assertStringContainsString('km', $map['drivers'][0]['mock']);

        $this->get(TripResource::getUrl('view', ['record' => $trip]))->assertOk()->assertSee('3 … 7.5 °C');
        $this->get(VehicleResource::getUrl())->assertOk()->assertSee('7.5');
        $trip->driver->forceFill(['last_seen_at' => null, 'last_lat' => null])->save();
        $this->get(route('track', $trip->stops()->first()->tracking_token))->assertOk()->assertSee('40.395');
        $this->assertNull($idle->refresh()->last_temp_c);
    }

    public function test_wialon_units_are_read_with_their_temperature(): void
    {
        $byImei = Vehicle::create(['plate' => '10-AA-001', 'gps_tracker_id' => '3520001']);
        $byName = Vehicle::create(['plate' => '10-BB-002']);
        $at = now()->subMinute()->getTimestamp();
        Http::fake(function (Request $r) use ($at) {
            $params = json_decode($r['params'], true);

            return Http::response(match ($r['svc']) {
                'token/login' => $params['token'] === 'tok' ? ['eid' => 'SID'] : ['error' => 8],
                'core/search_items' => $r['sid'] === 'SID' ? ['items' => [
                    ['id' => 11, 'nm' => 'Fura 1', 'uid' => '3520001', 'pos' => ['t' => $at, 'y' => 40.4, 'x' => 49.8, 's' => 60, 'c' => 45], 'sens' => ['1' => ['id' => 1, 'n' => 'Oil', 't' => 'fuel level'], '2' => ['id' => 2, 'n' => 'Reefer', 't' => 'temperature']]],
                    ['id' => 12, 'nm' => '10 BB 002', 'uid' => '3520002', 'pos' => ['t' => $at, 'y' => 40.5, 'x' => 49.9, 's' => 0, 'c' => 0], 'sens' => ['3' => ['id' => 3, 'n' => 'T', 't' => 'temperature']]],
                    ['id' => 13, 'nm' => 'Köhnə', 'uid' => '1', 'pos' => null],
                    ['id' => 14, 'nm' => 'Yad', 'uid' => '2', 'pos' => ['t' => $at, 'y' => 40.5, 'x' => 49.9]],
                ]] : ['error' => 1],
                'core/batch' => [['2' => -17.5], ['3' => -348201.3876]],
                'core/logout' => ['error' => 0],
            });
        });
        $connection = TrackerConnection::create(['name' => 'W', 'settings' => ['base_url' => 'https://wialon.test', 'secret' => 'tok']]);
        $this->artisan('gps:poll')->assertSuccessful();

        $this->assertSame([40.4, -17.5, 60.0], [$byImei->refresh()->last_lat, $byImei->last_temp_c, $byImei->last_speed_kmh]);
        $this->assertSame([40.5, null], [$byName->refresh()->last_lat, $byName->last_temp_c]);
        $this->assertSame('partial', $connection->refresh()->last_status);
        $this->assertStringContainsString('Yad', $connection->last_error);
        Http::assertSent(fn (Request $r) => $r['svc'] === 'core/logout');
        Http::assertNotSent(fn (Request $r) => str_contains($r->url(), 'tok'));

        Http::fake();
        $this->artisan('gps:poll')->expectsOutputToContain('0 tracker'); // not due yet
    }

    public function test_a_wrong_token_is_shown_in_the_panel(): void
    {
        Http::fake(['*' => Http::response(['error' => 8])]);
        $this->actingAs($this->makeUser($this->tenant));
        Filament::setCurrentPanel('app');
        Livewire::test(CreateTrackerConnection::class)->fillForm(['name' => 'W', 'settings.base_url' => 'https://wialon.test', 'settings.secret' => 'gizli-tok'])
            ->call('create')->assertHasNoFormErrors();
        $connection = TrackerConnection::sole();
        $this->artisan('gps:poll');
        $this->assertSame('error', $connection->refresh()->last_status);
        $this->get(TrackerConnectionResource::getUrl())->assertOk()->assertSee('token yanlışdır');
        $this->get(TrackerConnectionResource::getUrl('edit', ['record' => $connection]))->assertOk()->assertDontSee('gizli-tok');
    }
}
