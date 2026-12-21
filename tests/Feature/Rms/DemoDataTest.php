<?php

namespace Tests\Feature\Rms;

use App\Models\Driver;
use App\Models\Order;
use App\Models\Region;
use App\Models\Vehicle;
use App\Support\Rms\LoadPlan;
use App\Models\Zone;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class DemoDataTest extends TestCase
{
    use RefreshDatabase;

    public function test_demo_seed_is_enriched_for_grouping_and_idempotent(): void
    {
        config(['qsl.seed.demo_password' => 'Demo-Password-2026']);
        $tenant = $this->makeTenant(attributes: ['slug' => 'demo']);

        $this->artisan('qsl:demo', ['tenant' => 'demo'])->assertSuccessful();
        $this->actAsTenant($tenant);
        $orders = Order::query()->count();
        $this->assertSame(['AB', 'LL'], Region::query()->orderBy('code')->pluck('code')->all());
        $this->assertGreaterThan(0, Order::query()->where('type', 'return')->count());
        $this->assertSame(0, Order::query()->whereNull('region_id')->count());
        $this->assertTrue(Zone::query()->where('code', 'NSM')->first()->vehicles()->exists());
        $this->assertGreaterThan(0, (float) Order::query()->sum('total_boxes'));

        // Tractors with a 33-pallet semi-trailer (one reefer), each with a default driver.
        $kinds = Vehicle::query()->whereIn('plate', ['10-QS-107', '10-QS-108', '10-QS-109'])->orderBy('plate')->get()
            ->map(fn (Vehicle $v) => LoadPlan::look($v, null)['kind'])->all();
        $this->assertSame(['semi', 'semi', 'reefer'], $kinds);
        $this->assertSame(3, Driver::query()->whereIn('code', ['D7', 'D8', 'D9'])->whereNotNull('default_vehicle_id')->count());

        $this->actAsTenant(null);
        $this->artisan('qsl:demo', ['tenant' => 'demo', '--if-empty' => true])->assertSuccessful();
        $this->actAsTenant($tenant);
        $this->assertSame($orders, Order::query()->count(), 'second run adds nothing');
        $this->assertSame(1, Vehicle::query()->where('plate', '10-QS-107')->count());
    }
}
