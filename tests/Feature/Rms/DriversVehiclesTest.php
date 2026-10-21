<?php

namespace Tests\Feature\Rms;

use App\Filament\App\Resources\Drivers\DriverResource;
use App\Filament\App\Resources\Drivers\Pages\CreateDriver;
use App\Filament\App\Resources\Drivers\Pages\ListDrivers;
use App\Filament\App\Resources\Vehicles\VehicleResource;
use App\Models\Driver;
use App\Models\User;
use App\Models\Vehicle;
use App\Services\DriverAccountService;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class DriversVehiclesTest extends TestCase
{
    use RefreshDatabase;

    /** @return list<class-string> */
    private function resources(): array
    {
        return [DriverResource::class, VehicleResource::class];
    }

    public function test_admin_can_open_index_and_create_pages(): void
    {
        $admin = $this->makeUser($this->makeTenant());

        foreach ($this->resources() as $resource) {
            $this->actingAs($admin)->get($resource::getUrl('index', panel: 'app'))->assertOk();
            $this->actingAs($admin)->get($resource::getUrl('create', panel: 'app'))->assertOk();
        }
    }

    public function test_driver_role_is_forbidden(): void
    {
        $driver = $this->makeUser($this->makeTenant(), ['driver']);

        foreach ($this->resources() as $resource) {
            $this->actingAs($driver)->get($resource::getUrl('index', panel: 'app'))->assertForbidden();
        }
    }

    public function test_driver_with_account_is_created_and_linked(): void
    {
        $tenant = $this->makeTenant();
        $this->actingAs($this->makeUser($tenant));
        $this->actAsTenant($tenant);
        Filament::setCurrentPanel('app');

        $vehicle = Vehicle::create(['plate' => '10-AB-123', 'capacity_kg' => 1500]);

        Livewire::test(CreateDriver::class)
            ->fillForm([
                'code' => 'D-01',
                'name' => 'Elçin Məmmədov',
                'phone' => '+994501112233',
                'default_vehicle_id' => $vehicle->id,
                'shift_start' => '08:00',
                'shift_end' => '18:00',
                'account_email' => 'elcin@example.test',
                'account_password' => 'Strong-Pass-123',
            ])
            ->call('create')
            ->assertHasNoFormErrors();

        $driver = Driver::sole();
        $user = User::query()->where('email', 'elcin@example.test')->sole();
        $this->assertSame($user->id, $driver->user_id);
        $this->assertSame($tenant->id, $user->tenant_id);
        $this->assertTrue($user->hasRole('driver'));
        $this->assertSame($vehicle->id, $driver->default_vehicle_id);
    }

    public function test_max_drivers_limit_blocks_creation(): void
    {
        $tenant = $this->makeTenant(attributes: ['max_drivers' => 1]);
        $this->actingAs($this->makeUser($tenant));
        $this->actAsTenant($tenant);
        Filament::setCurrentPanel('app');

        Driver::create(['code' => 'D-01', 'name' => 'First']);

        Livewire::test(CreateDriver::class)
            ->fillForm(['code' => 'D-02', 'name' => 'Second', 'shift_start' => '08:00', 'shift_end' => '18:00'])
            ->call('create')
            ->assertNotified();

        $this->assertSame(1, Driver::count());
    }

    public function test_driver_of_another_tenant_is_not_found(): void
    {
        $a = $this->makeTenant();
        $b = $this->makeTenant();
        $adminA = $this->makeUser($a);

        $this->actAsTenant($b);
        $driver = Driver::create(['code' => 'B-1', 'name' => 'Tenant B driver']);
        $vehicle = Vehicle::create(['plate' => '99-BB-999']);
        $this->actAsTenant(null);

        $this->actingAs($adminA)->get(DriverResource::getUrl('edit', ['record' => $driver], panel: 'app'))->assertNotFound();
        $this->actingAs($adminA)->get(VehicleResource::getUrl('edit', ['record' => $vehicle], panel: 'app'))->assertNotFound();
    }

    public function test_reset_password_revokes_tokens_and_delete_deactivates_account(): void
    {
        $tenant = $this->makeTenant();
        $this->actingAs($this->makeUser($tenant));
        $this->actAsTenant($tenant);
        Filament::setCurrentPanel('app');

        $service = app(DriverAccountService::class);
        $driver = $service->createWithAccount(['code' => 'D-9', 'name' => 'Rauf', 'account_email' => 'rauf@example.test', 'account_password' => 'Strong-Pass-123']);
        $user = $driver->user;
        $user->createToken('phone');
        $this->assertSame(1, $user->tokens()->count());

        Livewire::test(ListDrivers::class)
            ->callTableAction('resetPassword', $driver, data: ['password' => 'Another-Pass-456'])
            ->assertHasNoTableActionErrors();

        $this->assertSame(0, $user->tokens()->count());
        $this->assertTrue(\Illuminate\Support\Facades\Hash::check('Another-Pass-456', $user->fresh()->password));

        $user->createToken('phone');
        Livewire::test(ListDrivers::class)->callTableAction('delete', $driver);

        $this->assertSoftDeleted($driver);
        $this->assertFalse($user->fresh()->is_active);
        $this->assertSame(0, $user->tokens()->count());
    }
}
