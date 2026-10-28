<?php

namespace Tests\Feature\Mobile;

use App\Enums\OrderStatus;
use App\Enums\TripStatus;
use App\Models\Customer;
use App\Models\Driver;
use App\Models\Order;
use App\Models\Payment;
use App\Models\ProofOfDelivery;
use App\Models\Tenant;
use App\Models\Trip;
use App\Models\User;
use App\Models\Vehicle;
use App\Models\Warehouse;
use App\Services\Orders\OrderService;
use App\Services\Routing\PlanningService;
use App\Support\Modules;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

class DriverApiTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $tenant;

    private Driver $driver;

    private User $user;

    private Trip $trip;

    protected function setUp(): void
    {
        parent::setUp();
        config(['integrations.routing.vroom_url' => null, 'integrations.routing.osrm_url' => null]);
        Storage::fake('local');

        $this->tenant = $this->makeTenant();
        $this->user = $this->makeUser($this->tenant, ['driver'], ['email' => 'driver@test.az']);
        $this->actAsTenant($this->tenant);

        $warehouse = Warehouse::create(['code' => 'W', 'name' => 'Depot', 'lat' => 40.38, 'lng' => 49.85]);
        $vehicle = Vehicle::create(['plate' => '10-AB-123', 'capacity_kg' => 1000]);
        $this->driver = Driver::create(['code' => 'D1', 'name' => 'Elçin']);
        $this->driver->forceFill(['user_id' => $this->user->id])->save();

        $ids = [];
        foreach ([1 => 40.40, 2 => 40.42] as $i => $lat) {
            Customer::create(['code' => "C{$i}", 'name' => "Market {$i}", 'lat' => $lat, 'lng' => 49.86]);
            $ids[] = app(OrderService::class)->upsert([
                'customer_code' => "C{$i}", 'payment_method' => 'cash',
                'lines' => [
                    ['sku' => 'A', 'name' => 'Su', 'quantity' => 10, 'unit_price' => 1],
                    ['sku' => 'B', 'name' => 'Çay', 'quantity' => 5, 'unit_price' => 2],
                ],
            ], 'erp')[0]->id;
        }

        $planning = app(PlanningService::class);
        $this->trip = $planning->createTrip(today(), $warehouse, $vehicle, $this->driver, $ids);
        $planning->markReady($this->trip);
        $this->actAsTenant(null);
    }

    private function login(string $device = 'device-1'): string
    {
        return $this->postJson('/api/mobile/v1/auth/login', [
            'email' => 'driver@test.az', 'password' => 'Secret-Pass-123', 'device_id' => $device, 'platform' => 'android',
        ])->assertOk()->json('token');
    }

    private function auth(string $token): array
    {
        return ['Authorization' => "Bearer {$token}", 'Accept' => 'application/json'];
    }

    private function stops(): \Illuminate\Support\Collection
    {
        $this->actAsTenant($this->tenant);

        return $this->trip->stops()->with('orders.lines')->get();
    }

    private function complete(string $token, int $stopId, array $payload, array $files = [])
    {
        return $this->post("/api/mobile/v1/driver/stops/{$stopId}/complete", ['payload' => json_encode($payload)] + $files, $this->auth($token));
    }

    public function test_login_returns_profile_and_replaces_token_per_device(): void
    {
        $this->postJson('/api/mobile/v1/auth/login', ['email' => 'driver@test.az', 'password' => 'wrong', 'device_id' => 'x'])
            ->assertStatus(422)->assertJsonPath('error.code', 'invalid_credentials');

        $first = $this->login();
        $this->getJson('/api/mobile/v1/me', $this->auth($first))
            ->assertOk()->assertJsonPath('apps.driver', true)->assertJsonPath('driver.code', 'D1');

        $second = $this->login();
        $this->assertSame(1, $this->user->tokens()->count(), 'one token per device');
        $this->app['auth']->forgetGuards();
        $this->getJson('/api/mobile/v1/me', $this->auth($first))->assertUnauthorized();
        $this->getJson('/api/mobile/v1/me', $this->auth($second))->assertOk();
    }

    public function test_web_session_users_without_mobile_module_are_rejected(): void
    {
        $this->tenant->update(['modules' => [Modules::RMS]]);

        $this->postJson('/api/mobile/v1/auth/login', ['email' => 'driver@test.az', 'password' => 'Secret-Pass-123', 'device_id' => 'x'])
            ->assertForbidden();
    }

    public function test_driver_sees_only_own_trips(): void
    {
        $token = $this->login();
        $this->getJson('/api/mobile/v1/driver/trips', $this->auth($token))
            ->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.number', $this->trip->number);

        $this->actAsTenant($this->tenant);
        $otherUser = $this->makeUser($this->tenant, ['driver'], ['email' => 'other@test.az']);
        $other = Driver::create(['code' => 'D2', 'name' => 'Other']);
        $other->forceFill(['user_id' => $otherUser->id])->save();
        $this->actAsTenant(null);

        $otherToken = $this->postJson('/api/mobile/v1/auth/login', ['email' => 'other@test.az', 'password' => 'Secret-Pass-123', 'device_id' => 'd2'])->json('token');
        $this->app['auth']->forgetGuards(); // tests reuse the app; real requests start fresh
        $this->getJson("/api/mobile/v1/driver/trips/{$this->trip->id}", $this->auth($otherToken))->assertNotFound();
        $this->getJson('/api/mobile/v1/driver/trips', $this->auth($otherToken))->assertJsonCount(0, 'data');
    }

    public function test_full_delivery_flow(): void
    {
        $token = $this->login();
        [$s1, $s2] = $this->stops()->all();

        // cannot deliver before starting
        $this->postJson("/api/mobile/v1/driver/stops/{$s1->id}/arrive", ['lat' => 40.40, 'lng' => 49.86], $this->auth($token))
            ->assertStatus(409)->assertJsonPath('error.code', 'trip_not_started');

        $this->postJson("/api/mobile/v1/driver/trips/{$this->trip->id}/start", ['odometer_km' => 1200], $this->auth($token))
            ->assertOk()->assertJsonPath('data.status', 'in_progress')->assertJsonCount(2, 'data.stops');

        // geofence: 2 km away is rejected
        $this->postJson("/api/mobile/v1/driver/stops/{$s1->id}/arrive", ['lat' => $s1->lat + 0.02, 'lng' => $s1->lng], $this->auth($token))
            ->assertStatus(409)->assertJsonPath('error.code', 'outside_geofence');
        $this->postJson("/api/mobile/v1/driver/stops/{$s1->id}/arrive", ['lat' => $s1->lat + 0.0001, 'lng' => $s1->lng + 0.0001], $this->auth($token))
            ->assertOk()->assertJsonPath('data.status', 'arrived');

        // stop 1: fully delivered with signature + cash
        $order1 = $s1->orders->first();
        $uuid = (string) Str::uuid();
        $payload = [
            'client_uuid' => $uuid,
            'orders' => [['order_id' => $order1->id, 'outcome' => 'delivered']],
            'recipient_name' => 'Kamran', 'lat' => $s1->lat, 'lng' => $s1->lng,
            'payment' => ['amount' => 20, 'method' => 'cash'],
        ];
        $signature = UploadedFile::fake()->image('sig.png', 300, 120);
        $this->complete($token, $s1->id, $payload, ['signature' => $signature])
            ->assertOk()->assertJsonPath('data.stop.status', 'completed');

        // offline retry with the same uuid is a no-op
        $this->complete($token, $s1->id, $payload)->assertOk();
        $this->actAsTenant($this->tenant);
        $this->assertSame(1, ProofOfDelivery::count());
        $this->assertSame(1, Payment::count());
        $this->assertSame(OrderStatus::Delivered, $order1->fresh()->status);
        Storage::disk('local')->assertExists(ProofOfDelivery::first()->signature_path);
        $this->actAsTenant(null);

        // stop 2: partial (3 of 10 water), with reason
        $order2 = $s2->orders->first();
        $water = $order2->lines->firstWhere('sku', 'A');
        $this->complete($token, $s2->id, [
            'client_uuid' => (string) Str::uuid(),
            'lat' => $s2->lat, 'lng' => $s2->lng,
            'orders' => [[
                'order_id' => $order2->id, 'outcome' => 'partial', 'reason_code' => 'CUSTOMER_REDUCED',
                'lines' => [['line_id' => $water->id, 'delivered_qty' => 3]],
            ]],
        ])->assertOk()->assertJsonPath('data.stop.status', 'partial');

        $this->actAsTenant($this->tenant);
        $this->assertSame(OrderStatus::PartiallyDelivered, $order2->fresh()->status);
        $this->assertEquals(3.0, $water->fresh()->delivered_qty);
        $this->actAsTenant(null);

        $this->postJson("/api/mobile/v1/driver/trips/{$this->trip->id}/finish", ['odometer_km' => 1260], $this->auth($token))
            ->assertOk()->assertJsonPath('data.status', 'completed');
    }

    public function test_failed_delivery_requires_a_reason_and_all_orders(): void
    {
        $token = $this->login();
        $this->postJson("/api/mobile/v1/driver/trips/{$this->trip->id}/start", [], $this->auth($token))->assertOk();
        $s1 = $this->stops()->first();
        $order = $s1->orders->first();

        $this->complete($token, $s1->id, [
            'client_uuid' => (string) Str::uuid(), 'lat' => $s1->lat, 'lng' => $s1->lng,
            'orders' => [['order_id' => $order->id, 'outcome' => 'failed']],
        ])->assertStatus(422);

        $this->complete($token, $s1->id, [
            'client_uuid' => (string) Str::uuid(), 'lat' => $s1->lat, 'lng' => $s1->lng,
            'orders' => [['order_id' => 999999, 'outcome' => 'delivered']],
        ])->assertStatus(422);

        $this->complete($token, $s1->id, [
            'client_uuid' => (string) Str::uuid(), 'lat' => $s1->lat, 'lng' => $s1->lng,
            'orders' => [['order_id' => $order->id, 'outcome' => 'failed', 'reason_code' => 'CLOSED']],
        ])->assertOk()->assertJsonPath('data.stop.status', 'failed');

        $this->actAsTenant($this->tenant);
        $this->assertSame(OrderStatus::Failed, $order->fresh()->status);
        $this->assertSame('CLOSED', $order->fresh()->failedReason->code);
    }

    public function test_gps_batch_updates_driver_position(): void
    {
        $token = $this->login();
        $this->postJson('/api/mobile/v1/driver/gps', ['points' => [
            ['lat' => 40.39, 'lng' => 49.85, 'recorded_at' => now()->subMinute()->toIso8601String(), 'battery' => 80],
            ['lat' => 40.395, 'lng' => 49.855, 'recorded_at' => now()->toIso8601String(), 'battery' => 79, 'speed' => 10],
        ]], $this->auth($token))->assertOk()->assertJsonPath('stored', 2);

        $this->actAsTenant($this->tenant);
        $this->assertEqualsWithDelta(40.395, $this->driver->fresh()->last_lat, 0.0001);
        $this->assertSame(79, $this->driver->fresh()->last_battery);
    }

    public function test_deactivated_user_loses_mobile_access(): void
    {
        $token = $this->login();
        $this->user->forceFill(['is_active' => false])->save();
        $this->app['auth']->forgetGuards();

        $this->getJson('/api/mobile/v1/driver/trips', $this->auth($token))->assertForbidden();
    }

    private function deliverFirstStopWithCash(string $token): \App\Models\TripStop
    {
        $this->postJson("/api/mobile/v1/driver/trips/{$this->trip->id}/start", [], $this->auth($token))->assertOk();
        $s1 = $this->stops()->first();
        $this->complete($token, $s1->id, [
            'client_uuid' => (string) Str::uuid(), 'lat' => $s1->lat, 'lng' => $s1->lng, 'recipient_name' => 'Kamran',
            'orders' => [['order_id' => $s1->orders->first()->id, 'outcome' => 'delivered']],
            'payment' => ['amount' => 20, 'method' => 'cash'],
        ], ['signature' => UploadedFile::fake()->image('s.png', 200, 80), 'photos' => [UploadedFile::fake()->image('p.jpg', 400, 300)]])->assertOk();

        return $s1;
    }

    public function test_admin_sees_proof_and_files_are_tenant_protected(): void
    {
        $token = $this->login();
        $stop = $this->deliverFirstStopWithCash($token);
        $this->app['auth']->forgetGuards();
        $this->app['auth']->shouldUse('web');

        $this->actAsTenant($this->tenant);
        $pod = ProofOfDelivery::sole();
        $order = $stop->orders->first();
        $admin = $this->makeUser($this->tenant);

        $this->actingAs($admin)
            ->get(\App\Filament\App\Resources\Orders\OrderResource::getUrl('view', ['record' => $order], panel: 'app'))
            ->assertOk()->assertSee('Kamran')->assertSee(route('pod.file', [$pod, 'signature']), false);
        $this->get(route('pod.file', [$pod, 'signature']))->assertOk();
        $this->get(route('pod.file', [$pod, 'photo', 0]))->assertOk();
        $this->get(route('pod.file', [$pod, 'photo', 3]))->assertNotFound();

        $other = $this->makeTenant();
        $this->actingAs($this->makeUser($other))->get(route('pod.file', [$pod, 'signature']))->assertNotFound();
    }

    public function test_cash_handover_reconciles_driver_cash(): void
    {
        $token = $this->login();
        $this->deliverFirstStopWithCash($token);
        $this->app['auth']->forgetGuards();
        $this->app['auth']->shouldUse('web');

        $this->actAsTenant($this->tenant);
        $service = app(\App\Services\Delivery\CashHandoverService::class);
        $this->assertSame(20.0, $service->outstanding($this->driver));

        $handover = $service->handover($this->driver, 19.5, 'qəpik çatmır', null);
        $this->assertSame(0.0, $service->outstanding($this->driver));
        $this->assertSame('handed_over', Payment::sole()->status);
        $this->assertEquals(20.0, (float) $handover->expected_amount);

        $this->actingAs($this->makeUser($this->tenant))
            ->get(\App\Filament\App\Resources\Payments\PaymentResource::getUrl('index', panel: 'app'))->assertOk()->assertSee('Elçin');
    }

    public function test_blocking_a_device_revokes_its_token(): void
    {
        $token = $this->login('phone-7');
        $this->actAsTenant($this->tenant);
        $device = \App\Models\MobileDevice::sole();
        $device->forceFill(['is_blocked' => true])->save();
        $this->app['auth']->forgetGuards();
        $this->actAsTenant(null);

        $this->getJson('/api/mobile/v1/me', $this->auth($token))->assertForbidden()->assertJsonPath('error.code', 'device_blocked');
        $this->postJson('/api/mobile/v1/auth/login', ['email' => 'driver@test.az', 'password' => 'Secret-Pass-123', 'device_id' => 'phone-7'])
            ->assertForbidden();
    }

    public function test_driver_groups_lookup_unskip_and_reoptimize(): void
    {
        $token = $this->login();
        $h = $this->auth($token);

        $this->actAsTenant($this->tenant);
        $order = Order::query()->orderBy('id')->first();
        $order->forceFill(['waybill_no' => 'S306.000777'])->save();
        $this->actAsTenant(null);

        $this->getJson('/api/mobile/v1/driver/trips', $h)->assertOk()
            ->assertJsonPath('data.0.reys_no', 1)->assertJsonPath('data.0.orders_count', 2);
        $this->getJson('/api/mobile/v1/driver/trips?from='.today()->subDays(7)->toDateString().'&to='.today()->toDateString(), $h)
            ->assertOk()->assertJsonCount(1, 'data');
        $detail = $this->getJson("/api/mobile/v1/driver/trips/{$this->trip->id}", $h)->assertOk();
        $this->assertSame('delivery', $detail->json('data.stops.0.orders.0.type'));

        // Barcode scan of the waybill finds the stop; unknown codes do not.
        $this->getJson('/api/mobile/v1/driver/lookup?code=S306.000777', $h)->assertOk()
            ->assertJsonPath('data.order_id', $order->id)->assertJsonPath('data.stop_id', $order->trip_stop_id);
        $this->getJson('/api/mobile/v1/driver/lookup?code=NOPE', $h)->assertNotFound();

        $stopId = $order->trip_stop_id;
        $this->postJson("/api/mobile/v1/driver/trips/{$this->trip->id}/start", [], $h)->assertOk();
        $this->postJson("/api/mobile/v1/driver/stops/{$stopId}/skip", ['note' => 'bağlıdır'], $h)->assertOk()->assertJsonPath('data.status', 'skipped');
        $this->postJson("/api/mobile/v1/driver/stops/{$stopId}/unskip", [], $h)->assertOk()->assertJsonPath('data.status', 'pending');

        // Standing at Market 2 it becomes the first stop.
        $this->postJson("/api/mobile/v1/driver/trips/{$this->trip->id}/reoptimize", ['lat' => 40.42, 'lng' => 49.86], $h)->assertOk()
            ->assertJsonPath('meta.changed', true)
            ->assertJsonPath('data.stops.0.customer.code', 'C2');
    }

    public function test_gps_times_in_utc_are_stored_in_app_timezone(): void
    {
        $h = $this->auth($this->login());
        $utc = now()->utc()->subMinute();

        $this->postJson('/api/mobile/v1/driver/gps', ['points' => [
            ['lat' => 40.40, 'lng' => 49.86, 'recorded_at' => $utc->format('Y-m-d\TH:i:s\Z')],
        ]], $h)->assertOk();

        $this->actAsTenant($this->tenant);
        $driver = $this->driver->fresh();
        $this->assertTrue($driver->isOnline(), 'a fix from a minute ago must not look hours old');
        $this->assertEqualsWithDelta(60, $driver->last_seen_at->diffInSeconds(now()), 5);
    }

    public function test_documents_password_and_inspection_rules(): void
    {
        $h = $this->auth($this->login());

        $this->getJson('/api/mobile/v1/me', $h)->assertOk()
            ->assertJsonPath('driver.require_inspection', true)->assertJsonPath('driver.track_location', true);

        // Sales documents of the ready trip; no returns.
        $docs = $this->getJson('/api/mobile/v1/driver/documents?kind=sales', $h)->assertOk();
        $docs->assertJsonCount(2, 'data')->assertJsonPath('meta.sales', 2)->assertJsonPath('meta.returns', 0);
        $this->assertSame($this->trip->id, $docs->json('data.0.trip.id'));
        $this->getJson('/api/mobile/v1/driver/documents?kind=sales&q=Market 2', $h)->assertJsonCount(1, 'data');
        $this->getJson('/api/mobile/v1/driver/documents?kind=returns', $h)->assertJsonCount(0, 'data');
        $this->getJson('/api/mobile/v1/driver/documents?state=done', $h)->assertJsonCount(0, 'data');

        // First (and only) trip of the day: inspection on start and on finish.
        $this->getJson('/api/mobile/v1/driver/trips', $h)->assertJsonPath('data.0.inspection_on_start', true)
            ->assertJsonPath('data.0.inspection_on_finish', true);

        $this->actAsTenant($this->tenant);
        \App\Models\VehicleInspection::query()->create([
            'client_uuid' => (string) Str::uuid(), 'vehicle_id' => $this->trip->vehicle_id, 'driver_id' => $this->driver->id,
            'type' => 'pre_trip', 'checklist' => [['key' => 'tires', 'ok' => true]],
        ]);
        // A second trip planned later today: the first one is no longer the last.
        app(PlanningService::class)->createTrip(today(), Warehouse::sole(), Vehicle::sole(), $this->driver);
        $this->actAsTenant(null);
        $this->getJson("/api/mobile/v1/driver/trips/{$this->trip->id}", $h)
            ->assertJsonPath('data.inspection_on_start', false)->assertJsonPath('data.inspection_on_finish', false);

        // The dispatcher can switch inspection off for the driver.
        $this->actAsTenant($this->tenant);
        $this->driver->update(['require_inspection' => false]);
        $this->actAsTenant(null);
        $this->getJson('/api/mobile/v1/driver/trips', $h)->assertJsonPath('data.0.inspection_on_finish', false);

        $this->postJson('/api/mobile/v1/me/password', ['current_password' => 'wrong', 'password' => 'New-Secret-456', 'password_confirmation' => 'New-Secret-456'], $h)
            ->assertStatus(422)->assertJsonValidationErrors('current_password');
        $this->postJson('/api/mobile/v1/me/password', ['current_password' => 'Secret-Pass-123', 'password' => 'New-Secret-456', 'password_confirmation' => 'New-Secret-456'], $h)
            ->assertOk();
        $this->assertTrue(\Illuminate\Support\Facades\Hash::check('New-Secret-456', $this->user->fresh()->password));
    }

    public function test_mobile_login_enforces_two_factor(): void
    {
        $google2fa = new \PragmaRX\Google2FA\Google2FA;
        $secret = $google2fa->generateSecretKey();
        $this->user->saveAppAuthenticationSecret($secret);
        $creds = ['email' => 'driver@test.az', 'password' => 'Secret-Pass-123', 'device_id' => 'mfa-phone'];

        $this->postJson('/api/mobile/v1/auth/login', $creds)->assertStatus(422)->assertJsonPath('error.code', 'otp_required');
        $this->postJson('/api/mobile/v1/auth/login', $creds + ['otp' => '000000'])->assertStatus(422)->assertJsonPath('error.code', 'invalid_otp');
        $this->postJson('/api/mobile/v1/auth/login', $creds + ['otp' => $google2fa->getCurrentOtp($secret)])->assertOk()->assertJsonStructure(['token']);
    }

    public function test_company_mfa_requirement_blocks_users_without_2fa(): void
    {
        $this->tenant->update(['settings' => ['security' => ['require_mfa' => true]]]);

        $this->postJson('/api/mobile/v1/auth/login', ['email' => 'driver@test.az', 'password' => 'Secret-Pass-123', 'device_id' => 'x'])
            ->assertForbidden()->assertJsonPath('error.code', 'mfa_setup_required');
    }
}
