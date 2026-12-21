<?php

namespace Tests\Feature\Rms;

use App\Filament\App\Pages\LoadPlanBoard;
use App\Filament\App\Resources\VehicleModels\Pages\CreateVehicleModel;
use App\Filament\App\Resources\VehicleModels\Pages\EditVehicleModel;
use App\Filament\App\Resources\VehicleModels\VehicleModelResource;
use App\Models\Customer;
use App\Models\Driver;
use App\Models\Tenant;
use App\Models\Trip;
use App\Models\Vehicle;
use App\Models\VehicleModel;
use App\Models\Warehouse;
use App\Services\Orders\OrderService;
use App\Services\Routing\PlanningService;
use App\Support\Rms\LoadPlan;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Tests\TestCase;

/** Real vehicle model photos: upload, cargo space marking, use on the load plan. */
class VehicleModelPhotoTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['integrations.routing.vroom_url' => null, 'integrations.routing.osrm_url' => null]);
        Storage::fake('local');
    }

    private function trip(Tenant $tenant, array $vehicle): Trip
    {
        $this->actAsTenant($tenant);
        $warehouse = Warehouse::create(['code' => 'W'.Str::random(4), 'name' => 'Depot', 'lat' => 40.38, 'lng' => 49.85]);
        $driver = Driver::create(['code' => 'D'.Str::random(4), 'name' => 'Rəşad Məmmədov']);
        $vehicle = Vehicle::create(['plate' => '10-QS-'.rand(100, 999), 'type' => 'truck', 'capacity_kg' => 24000, ...$vehicle]);
        $code = 'C'.Str::random(4);
        Customer::create(['code' => $code, 'name' => 'Market', 'lat' => 40.39, 'lng' => 49.86]);
        $id = app(OrderService::class)->upsert(['customer_code' => $code, 'delivery_date' => today()->toDateString(),
            'lines' => [['sku' => 'A', 'name' => 'Su', 'quantity' => 1, 'unit_price' => 2, 'weight_kg' => 500]]], 'erp')[0]->id;
        $planning = app(PlanningService::class);
        $trip = $planning->createTrip(today(), $warehouse, $vehicle, $driver, [$id]);
        $planning->markReady($trip);

        return $trip->fresh();
    }

    private function model(array $marking = null): VehicleModel
    {
        Storage::disk('local')->put('vehicle-models/x/scania.jpg', 'jpeg-bytes');

        return VehicleModel::create(['brand' => 'Scania', 'model' => 'R500', 'kind' => 'semi', 'photo_path' => 'vehicle-models/x/scania.jpg',
            'marking' => $marking ?? ['box' => ['x' => 30, 'y' => 8, 'w' => 68, 'h' => 55], 'axles' => [12, 27, 78, 84, 90], 'ratio' => 3.2]]);
    }

    public function test_admin_uploads_a_photo_and_marks_the_cargo_space(): void
    {
        $tenant = $this->makeTenant();
        $this->actAsTenant($tenant);
        $this->actingAs($this->makeUser($tenant, ['admin']));
        Filament::setCurrentPanel('app');

        $this->get(VehicleModelResource::getUrl('index'))->assertOk();
        $this->get(VehicleModelResource::getUrl('create', ['brand' => 'Scania', 'model' => 'R500']))->assertOk()->assertSee('Scania');

        Livewire::test(CreateVehicleModel::class)
            ->fillForm(['brand' => 'Scania', 'model' => 'R500', 'kind' => 'semi', 'photo_path' => UploadedFile::fake()->image('scania.jpg', 1200, 380)])
            ->call('create')->assertHasNoFormErrors();
        $model = VehicleModel::query()->sole();
        $this->assertSame($tenant->id, $model->tenant_id);
        $this->assertStringStartsWith('vehicle-models/'.$tenant->id.'/', $model->photo_path);
        Storage::disk('local')->assertExists($model->photo_path);
        $this->assertFalse($model->isMarked());

        $marking = ['box' => ['x' => 31.5, 'y' => 6, 'w' => 66, 'h' => 58], 'axles' => [11, 26, 80, 86, 92], 'ratio' => 3.158];
        Livewire::test(EditVehicleModel::class, ['record' => $model->id])
            ->assertSee('Kuzovu çək')
            ->fillForm(['marking' => $marking])->call('save')->assertHasNoFormErrors();
        $this->assertTrue($model->fresh()->isMarked());
        $this->assertSame(31.5, (float) $model->fresh()->marking['box']['x']);

        // Same brand + model twice is refused.
        Livewire::test(CreateVehicleModel::class)
            ->fillForm(['brand' => 'Scania', 'model' => 'R500', 'kind' => 'semi'])->call('create')->assertHasFormErrors(['model' => 'unique']);
    }

    public function test_load_plan_draws_the_pallets_on_the_marked_photo(): void
    {
        $tenant = $this->makeTenant();
        $trip = $this->trip($tenant, ['brand' => 'SCANIA ', 'model' => 'r500', 'capacity_pallets' => 33]);
        $model = $this->model();
        $this->actingAs($this->makeUser($tenant, ['dispatcher']));
        Filament::setCurrentPanel('app');

        $page = Livewire::test(LoadPlanBoard::class, ['tripId' => $trip->id]);
        $plan = $page->instance()->plan($trip);

        $this->assertSame($model->photoUrl(), $plan['photo']);
        $this->assertSame([30.0, 8.0, 68.0, 55.0], $plan['art']['box']);
        // Semi: front, drive, and the three trailer axles averaged into one group.
        $this->assertSame(['front' => 12.0, 'drive' => 27.0, 'trailer' => 84.0], $plan['art']['axles']);
        $page->assertSee('is-photo')->assertSee('--ratio:3.2', false);

        $this->get($model->photoUrl())->assertOk();
    }

    public function test_unmarked_photo_falls_back_to_the_built_in_image_and_links_to_marking(): void
    {
        $tenant = $this->makeTenant();
        $trip = $this->trip($tenant, ['brand' => 'Scania', 'model' => 'R500']);
        $model = $this->model(['box' => null, 'axles' => []]);
        $this->actingAs($this->makeUser($tenant, ['admin']));
        Filament::setCurrentPanel('app');

        $page = Livewire::test(LoadPlanBoard::class, ['tripId' => $trip->id]);
        $plan = $page->instance()->plan($trip);
        $this->assertFalse($plan['custom_photo']);
        $this->assertStringEndsWith('images/vehicles/semi.webp', $plan['photo']);
        $page->assertSee('Bu modelin öz fotosunu əlavə et')
            ->assertSee(VehicleModelResource::getUrl('edit', ['record' => $model]), false);
    }

    public function test_built_in_image_follows_vehicle_type_size_and_model_choice(): void
    {
        $this->assertSame('semi', LoadPlan::kindOf('truck', 33));
        $this->assertSame('reefer', LoadPlan::kindOf('refrigerated', 33));
        $this->assertSame('rigid', LoadPlan::kindOf('truck', 12));
        $this->assertSame('small', LoadPlan::kindOf('refrigerated', 6));
        $this->assertSame('medium', LoadPlan::kindOf('van', 12));
        $this->assertSame('van', LoadPlan::kindOf('van', null));
        foreach (LoadPlan::ART as $kind => $art) {
            $this->assertFileExists(public_path($art['image']), $kind);
        }

        $tenant = $this->makeTenant();
        $trip = $this->trip($tenant, ['type' => 'van', 'brand' => 'Isuzu', 'model' => 'NPR', 'capacity_pallets' => 12]);
        $this->actingAs($this->makeUser($tenant, ['dispatcher']));
        Filament::setCurrentPanel('app');

        $page = Livewire::test(LoadPlanBoard::class, ['tripId' => $trip->id]);
        $this->assertSame('medium', $page->instance()->plan($trip)['kind']);
        $page->assertSee('images/vehicles/medium.webp', false)->assertSee('Arxa ox');

        // The company says this model is a big 3-axle truck: no photo needed, the built-in image changes.
        VehicleModel::create(['brand' => 'ISUZU', 'model' => 'npr', 'kind' => 'rigid']);
        $page = Livewire::test(LoadPlanBoard::class, ['tripId' => $trip->id]);
        $this->assertSame('rigid', $page->instance()->plan($trip)['kind']);
        $page->assertSee('images/vehicles/rigid.webp', false);
    }

    public function test_photo_is_private_to_the_company(): void
    {
        $a = $this->makeTenant();
        $this->actAsTenant($a);
        $model = $this->model();
        $url = $model->photoUrl();

        $b = $this->makeTenant();
        $this->actAsTenant($b);
        $this->actingAs($this->makeUser($b, ['admin']));
        $this->get($url)->assertNotFound();

        $this->actAsTenant($a);
        $this->actingAs($this->makeUser($a, ['warehouse_worker']));
        $this->get($url)->assertForbidden();
    }
}
