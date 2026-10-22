<?php

namespace Tests\Feature\Rms;

use App\Filament\App\Pages\ZoneDivision;
use App\Models\Customer;
use App\Models\Driver;
use App\Models\Vehicle;
use App\Models\Zone;
use App\Support\Geo\OsmUnits;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;
use Tests\TestCase;

class ZoneDivisionTest extends TestCase
{
    use RefreshDatabase;

    private const BAKU = 2415335;

    private function square(float $lng, float $lat, float $d = 0.05): array
    {
        return ['type' => 'Polygon', 'coordinates' => [[[$lng, $lat], [$lng + $d, $lat], [$lng + $d, $lat + $d], [$lng, $lat + $d], [$lng, $lat]]]];
    }

    private ?\App\Models\User $user = null;

    private function login(array $roles = ['admin']): void
    {
        $tenant = $this->makeTenant();
        $this->actingAs($this->user = $this->makeUser($tenant, $roles));
        $this->actAsTenant($tenant);
        Filament::setCurrentPanel('app');
    }

    public function test_zone_is_saved_with_drivers_vehicles_and_customers_follow(): void
    {
        $this->login();
        $driver = Driver::create(['code' => 'D1', 'name' => 'Driver']);
        $vehicle = Vehicle::create(['plate' => '10-AA-001', 'capacity_kg' => 1000]);
        $inside = Customer::create(['code' => 'IN', 'name' => 'Inside', 'lat' => 40.42, 'lng' => 49.87]);

        $this->get(ZoneDivision::getUrl())->assertOk()->assertSee('qslZoneWizard');

        $page = Livewire::test(ZoneDivision::class);
        $zones = $page->instance()->saveZone([
            'name' => 'Nərimanov', 'color' => '#6366f1', 'city_osm_id' => self::BAKU, 'city_name' => 'Bakı', 'mode' => 'units',
            'polygon' => $this->square(49.85, 40.40),
            'units' => [['osm_id' => 1, 'osm_type' => 'relation', 'name' => 'Nərimanov rayonu', 'kind' => 'rayon']],
            'delivery_days' => [1, 3, 5], 'driver_ids' => [$driver->id, 999999], 'vehicle_ids' => [$vehicle->id],
        ]);

        $this->assertCount(1, $zones);
        $zone = Zone::sole();
        $this->assertSame('NERIMANOV', $zone->code);
        $this->assertSame('Bakı', $zone->city_name);
        $this->assertSame([$driver->id], $zone->drivers()->pluck('drivers.id')->all(), 'foreign ids are dropped');
        $this->assertSame([$vehicle->id], $zone->vehicles()->pluck('vehicles.id')->all());
        $this->assertSame($zone->id, $inside->fresh()->zone_id);

        // Update keeps the code, a second zone gets a unique one.
        $page->instance()->saveZone(['id' => $zone->id, 'name' => 'Nərimanov', 'color' => '#ef4444', 'mode' => 'draw', 'polygon' => $this->square(49.85, 40.40)]);
        $page->instance()->saveZone(['name' => 'Nərimanov', 'color' => '#10b981', 'mode' => 'draw', 'polygon' => $this->square(49.95, 40.40)]);
        $this->assertSame(['NERIMANOV', 'NERIMANOV2'], Zone::query()->orderBy('id')->pluck('code')->all());
        $this->assertSame('#ef4444', $zone->fresh()->color);

        // Invalid geometry is rejected.
        $this->assertNull($page->instance()->saveZone(['name' => 'Bad', 'color' => '#10b981', 'mode' => 'draw', 'polygon' => ['type' => 'Polygon', 'coordinates' => [[[1, 2], [3, 4]]]]]));

        $page->instance()->deleteZone($zone->id);
        $this->assertNull($inside->fresh()->zone_id);
    }

    public function test_viewer_cannot_open_the_wizard(): void
    {
        $this->login(['viewer']);
        $this->get(ZoneDivision::getUrl())->assertForbidden(); // viewer has no zones.view
    }

    public function test_dispatcher_cannot_delete_zones(): void
    {
        $this->login(['dispatcher']);
        $this->get(ZoneDivision::getUrl())->assertOk();
        $this->expectException(\Symfony\Component\HttpKernel\Exception\HttpException::class);
        Livewire::test(ZoneDivision::class)->instance()->deleteZone(1);
    }

    public function test_city_units_are_fetched_from_overpass_and_cached(): void
    {
        $this->login(['dispatcher']);
        @unlink(app(OsmUnits::class)->path(self::BAKU));

        Http::fake(['*' => Http::response(['elements' => [
            ['type' => 'way', 'id' => 11, 'tags' => ['name' => 'Bilgəh', 'place' => 'suburb'], 'geometry' => [
                ['lat' => 40.56, 'lon' => 50.02], ['lat' => 40.56, 'lon' => 50.05], ['lat' => 40.59, 'lon' => 50.05], ['lat' => 40.59, 'lon' => 50.02], ['lat' => 40.56, 'lon' => 50.02],
            ]],
            ['type' => 'way', 'id' => 12, 'tags' => ['name' => 'Gəncə kəndi', 'place' => 'village'], 'geometry' => [
                ['lat' => 40.6, 'lon' => 46.3], ['lat' => 40.6, 'lon' => 46.31], ['lat' => 40.61, 'lon' => 46.31], ['lat' => 40.6, 'lon' => 46.3],
            ]],
        ]])]);

        // queue is sync in tests: the job runs and the next poll is served from cache
        $this->getJson(route('geo.city-units', self::BAKU))->assertStatus(202);
        $this->actingAs($this->user); // a processed job resets the auth guards
        $response = $this->getJson(route('geo.city-units', self::BAKU))->assertOk();

        $this->assertSame(['Bilgəh'], collect($response->json('units.features'))->pluck('properties.name')->all(), 'units outside the city are dropped');
        $this->assertSame('qesebe', $response->json('units.features.0.properties.kind'));
        $this->getJson(route('geo.city-units', 1))->assertNotFound();

        @unlink(app(OsmUnits::class)->path(self::BAKU));
    }
}
