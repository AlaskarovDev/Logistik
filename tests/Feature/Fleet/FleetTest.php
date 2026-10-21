<?php

namespace Tests\Feature\Fleet;

use App\Filament\App\Pages\FleetDashboard;
use App\Filament\App\Resources\FuelLogs\FuelLogResource;
use App\Filament\App\Resources\MaintenanceSchedules\MaintenanceScheduleResource;
use App\Filament\App\Resources\VehicleDocuments\VehicleDocumentResource;
use App\Filament\App\Resources\VehicleInspections\VehicleInspectionResource;
use App\Filament\App\Resources\WorkOrders\WorkOrderResource;
use App\Models\Driver;
use App\Models\FuelLog;
use App\Models\MaintenanceSchedule;
use App\Models\Tenant;
use App\Models\User;
use App\Models\Vehicle;
use App\Models\VehicleDocument;
use App\Models\VehicleInspection;
use App\Models\WorkOrder;
use App\Services\Fleet\FleetService;
use App\Support\Modules;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

class FleetTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $tenant;

    private Vehicle $vehicle;

    protected function setUp(): void
    {
        parent::setUp();
        $this->tenant = $this->makeTenant();
        $this->actAsTenant($this->tenant);
        $this->vehicle = Vehicle::create(['plate' => '10-FL-001', 'capacity_kg' => 1500, 'fuel_norm_l100' => 12, 'odometer_km' => 10000]);
    }

    private function fuel(string $at, float $liters, int $km, bool $full = true, float $amount = 0): FuelLog
    {
        return app(FleetService::class)->recordFuel([
            'vehicle_id' => $this->vehicle->id, 'filled_at' => Carbon::parse($at), 'liters' => $liters,
            'amount' => $amount ?: $liters, 'odometer_km' => $km, 'full_tank' => $full,
        ]);
    }

    public function test_full_tank_consumption_and_norm_deviation(): void
    {
        $this->fuel('2026-10-01 08:00', 50, 10000);          // baseline full tank (not counted)
        $this->fuel('2026-10-05 08:00', 20, 10200, false);   // partial fill, counted
        $this->fuel('2026-10-10 08:00', 46, 10500, true);    // closing full tank

        $stats = app(FleetService::class)->consumption($this->vehicle, Carbon::parse('2026-10-01'), Carbon::parse('2026-10-31 23:59'));

        $this->assertSame(500, $stats['distance_km']);
        $this->assertEqualsWithDelta(66.0, $stats['liters'], 0.001);
        $this->assertEqualsWithDelta(13.2, $stats['l100'], 0.001);
        $this->assertEqualsWithDelta(10.0, $stats['deviation_pct'], 0.001);
        $this->assertEqualsWithDelta(116 / 500, $stats['cost_per_km'], 0.001);
        $this->assertSame(10500, $this->vehicle->fresh()->odometer_km, 'fuel odometer advances the vehicle');
    }

    public function test_expiring_documents_from_all_sources(): void
    {
        VehicleDocument::create(['vehicle_id' => $this->vehicle->id, 'type' => 'permit', 'expires_at' => today()->addDays(10)]);
        VehicleDocument::create(['vehicle_id' => $this->vehicle->id, 'type' => 'other', 'expires_at' => today()->addDays(90)]);
        $this->vehicle->update(['insurance_expires_at' => today()->subDay()]);
        Driver::create(['code' => 'D9', 'name' => 'Rauf', 'license_expires_at' => today()->addDays(5)]);

        $items = app(FleetService::class)->expiringDocuments(30);

        $this->assertCount(3, $items);
        $this->assertSame(-1, $items->first()['days_left'], 'sorted by date, expired first');
    }

    public function test_schedule_due_logic(): void
    {
        $byKm = MaintenanceSchedule::create(['vehicle_id' => $this->vehicle->id, 'name' => 'Yağ', 'interval_km' => 10000, 'last_done_km' => 1000]);
        $this->assertSame(11000, $byKm->nextDueKm());
        $this->assertFalse($byKm->isDue(9500));
        $this->assertTrue($byKm->isDue(10100), 'within 1000 km warning');

        $byDate = MaintenanceSchedule::create(['vehicle_id' => $this->vehicle->id, 'name' => 'Baxış', 'interval_days' => 30, 'last_done_at' => today()->subDays(20)]);
        $this->assertTrue($byDate->isDue(0), 'due in 10 days, warning window 14');
        $byDate->update(['last_done_at' => today()]);
        $this->assertFalse($byDate->fresh()->isDue(0));
    }

    public function test_work_order_completion_updates_schedule_and_odometer(): void
    {
        $schedule = MaintenanceSchedule::create(['vehicle_id' => $this->vehicle->id, 'name' => 'Yağ', 'interval_km' => 10000, 'last_done_km' => 0]);
        $order = WorkOrder::create(['vehicle_id' => $this->vehicle->id, 'maintenance_schedule_id' => $schedule->id, 'title' => 'Yağ dəyişmə']);

        app(FleetService::class)->completeWorkOrder($order, 12000, 85.5);

        $this->assertSame('done', $order->fresh()->status);
        $this->assertSame(12000, $schedule->fresh()->last_done_km);
        $this->assertTrue($schedule->fresh()->last_done_at->isToday());
        $this->assertSame(12000, $this->vehicle->fresh()->odometer_km);
    }

    public function test_inspection_with_defect_opens_work_order_and_is_idempotent(): void
    {
        $uuid = (string) Str::uuid();
        $data = ['client_uuid' => $uuid, 'vehicle_id' => $this->vehicle->id, 'type' => 'pre_trip', 'odometer_km' => 10050, 'checklist' => [
            ['key' => 'tires', 'label' => 'Təkərlər', 'ok' => true],
            ['key' => 'lights', 'label' => 'İşıqlar', 'ok' => false, 'note' => 'sol stop'],
        ]];

        $first = app(FleetService::class)->recordInspection($data);
        $again = app(FleetService::class)->recordInspection($data);

        $this->assertSame($first->id, $again->id);
        $this->assertSame('defect', $first->status);
        $this->assertSame(1, VehicleInspection::count());
        $order = WorkOrder::sole();
        $this->assertSame('repair', $order->type);
        $this->assertStringContainsString('sol stop', $order->description);

        app(FleetService::class)->completeWorkOrder($order, null, 20);
        $this->assertSame('resolved', $first->fresh()->status);
    }

    public function test_mobile_inspection_and_fuel_endpoints(): void
    {
        Storage::fake('local');
        $user = $this->makeUser($this->tenant, ['driver'], ['email' => 'fleetdriver@test.az']);
        $driver = Driver::create(['code' => 'D1', 'name' => 'Elçin', 'default_vehicle_id' => $this->vehicle->id]);
        $driver->forceFill(['user_id' => $user->id])->save();
        $this->actAsTenant(null);

        $token = $this->postJson('/api/mobile/v1/auth/login', ['email' => 'fleetdriver@test.az', 'password' => 'Secret-Pass-123', 'device_id' => 'p1'])
            ->assertOk()->json('token');
        $h = ['Authorization' => "Bearer {$token}", 'Accept' => 'application/json'];

        $items = $this->getJson('/api/mobile/v1/driver/inspection-checklist', $h)
            ->assertOk()->assertJsonPath('data.vehicle.plate', '10-FL-001')->json('data.items');
        $this->assertNotContains('fridge', array_column($items, 'key'), 'not a refrigerated vehicle');

        $payload = ['client_uuid' => (string) Str::uuid(), 'type' => 'pre_trip', 'odometer_km' => 10100,
            'checklist' => [['key' => 'tires', 'ok' => true], ['key' => 'brakes', 'ok' => false, 'note' => 'səs gəlir']]];
        $this->post('/api/mobile/v1/driver/inspections', ['payload' => json_encode($payload), 'photos' => [UploadedFile::fake()->image('a.jpg')]], $h)
            ->assertOk()->assertJsonPath('data.status', 'defect');
        $this->post('/api/mobile/v1/driver/inspections', ['payload' => json_encode($payload)], $h)->assertOk();

        $fuel = ['client_uuid' => (string) Str::uuid(), 'liters' => 40, 'amount' => 40, 'odometer_km' => 10150, 'full_tank' => true];
        $this->postJson('/api/mobile/v1/driver/fuel', $fuel, $h)->assertOk()->assertJsonPath('data.price_per_liter', 1);
        $this->postJson('/api/mobile/v1/driver/fuel', $fuel, $h)->assertOk();

        $this->actAsTenant($this->tenant);
        $inspection = VehicleInspection::sole();
        $this->assertSame('Əyləc sistemi', $inspection->checklist[1]['label']);
        Storage::disk('local')->assertExists($inspection->photo_paths[0]);
        $this->assertSame(1, FuelLog::count());
        $this->assertSame(10150, $this->vehicle->fresh()->odometer_km);

        // module switched off → 403 module_disabled
        $this->tenant->update(['modules' => [Modules::RMS, Modules::MOBILE]]);
        $this->app['auth']->forgetGuards();
        $this->actAsTenant(null);
        $this->postJson('/api/mobile/v1/driver/fuel', ['client_uuid' => (string) Str::uuid(), 'liters' => 1], $h)
            ->assertForbidden()->assertJsonPath('error.code', 'module_disabled');
    }

    public function test_pages_open_for_admin(): void
    {
        $admin = $this->makeUser($this->tenant);
        MaintenanceSchedule::create(['vehicle_id' => $this->vehicle->id, 'name' => 'Yağ', 'interval_km' => 10000]);
        $inspection = app(FleetService::class)->recordInspection(['client_uuid' => (string) Str::uuid(), 'vehicle_id' => $this->vehicle->id, 'type' => 'post_trip',
            'checklist' => [['key' => 'tires', 'label' => 'Təkərlər', 'ok' => false]]]);
        $this->fuel('2026-10-01 08:00', 50, 10000);

        $this->actingAs($admin);
        $this->get(FleetDashboard::getUrl(panel: 'app'))->assertOk()->assertSee('10-FL-001');
        foreach ([FuelLogResource::class, WorkOrderResource::class, MaintenanceScheduleResource::class, VehicleDocumentResource::class, VehicleInspectionResource::class] as $resource) {
            $this->get($resource::getUrl('index', panel: 'app'))->assertOk();
        }
        foreach ([FuelLogResource::class, WorkOrderResource::class, MaintenanceScheduleResource::class, VehicleDocumentResource::class] as $resource) {
            $this->get($resource::getUrl('create', panel: 'app'))->assertOk();
        }
        $this->get(VehicleInspectionResource::getUrl('view', ['record' => $inspection], panel: 'app'))->assertOk()->assertSee('Təkərlər');
    }

    public function test_driver_role_cannot_open_fleet_pages(): void
    {
        $this->actingAs($this->makeUser($this->tenant, ['driver']));
        $this->get(FleetDashboard::getUrl(panel: 'app'))->assertForbidden();
        $this->get(FuelLogResource::getUrl('index', panel: 'app'))->assertForbidden();
    }

    public function test_fleet_pages_are_hidden_without_the_module(): void
    {
        $this->tenant->update(['modules' => [Modules::RMS]]);
        $this->actingAs($this->makeUser($this->tenant));

        $this->get(FuelLogResource::getUrl('index', panel: 'app'))->assertForbidden();
    }

    public function test_other_tenants_fuel_log_is_not_reachable(): void
    {
        $log = $this->fuel('2026-10-01 08:00', 50, 10000);
        $other = $this->makeTenant();

        $this->actingAs($this->makeUser($other))
            ->get(FuelLogResource::getUrl('edit', ['record' => $log], panel: 'app'))->assertNotFound();
    }

    public function test_fleet_alerts_notify_fleet_users(): void
    {
        VehicleDocument::create(['vehicle_id' => $this->vehicle->id, 'type' => 'insurance', 'expires_at' => today()->addDays(3)]);
        $manager = $this->makeUser($this->tenant, ['fleet_manager']);
        $driverUser = $this->makeUser($this->tenant, ['driver']);
        $this->actAsTenant(null);

        $this->artisan('fleet:alerts')->assertSuccessful();

        $this->assertSame(1, $manager->notifications()->count());
        $this->assertSame(0, $driverUser->notifications()->count());
        $this->assertStringContainsString('10-FL-001', json_encode($manager->notifications()->first()->data, JSON_UNESCAPED_UNICODE));
    }
}
