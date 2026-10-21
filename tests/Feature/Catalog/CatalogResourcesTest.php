<?php

namespace Tests\Feature\Catalog;

use App\Filament\App\Resources\Customers\CustomerResource;
use App\Filament\App\Resources\Customers\Pages\CreateCustomer;
use App\Filament\App\Resources\Items\ItemResource;
use App\Filament\App\Resources\Reasons\ReasonResource;
use App\Filament\App\Resources\Warehouses\WarehouseResource;
use App\Models\Customer;
use App\Models\Item;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class CatalogResourcesTest extends TestCase
{
    use RefreshDatabase;

    /** @return list<class-string> */
    private function resources(): array
    {
        return [WarehouseResource::class, CustomerResource::class, ItemResource::class, ReasonResource::class];
    }

    public function test_admin_can_open_index_and_create_pages(): void
    {
        $admin = $this->makeUser($this->makeTenant());

        foreach ($this->resources() as $resource) {
            $this->actingAs($admin)->get($resource::getUrl('index', panel: 'app'))->assertOk();
            $this->actingAs($admin)->get($resource::getUrl('create', panel: 'app'))->assertOk();
        }
    }

    public function test_driver_is_forbidden(): void
    {
        $driver = $this->makeUser($this->makeTenant(), ['driver']);

        foreach ($this->resources() as $resource) {
            $this->actingAs($driver)->get($resource::getUrl('index', panel: 'app'))->assertForbidden();
        }
    }

    public function test_record_of_another_tenant_is_not_found(): void
    {
        $a = $this->makeTenant();
        $b = $this->makeTenant();
        $adminA = $this->makeUser($a);

        $this->actAsTenant($b);
        $customer = Customer::create(['code' => 'B-1', 'name' => 'Tenant B customer']);
        $item = Item::create(['sku' => 'B-SKU', 'name' => 'Tenant B item']);
        $this->actAsTenant(null);

        $this->actingAs($adminA)->get(CustomerResource::getUrl('edit', ['record' => $customer], panel: 'app'))->assertNotFound();
        $this->actingAs($adminA)->get(ItemResource::getUrl('edit', ['record' => $item], panel: 'app'))->assertNotFound();
    }

    public function test_customer_created_via_form_belongs_to_acting_tenant(): void
    {
        $tenant = $this->makeTenant();
        $admin = $this->makeUser($tenant);
        $this->actingAs($admin);
        $this->actAsTenant($tenant);
        Filament::setCurrentPanel('app');

        Livewire::test(CreateCustomer::class)
            ->fillForm([
                'code' => 'C-100',
                'name' => 'Araz Market',
                'delivery_days' => [1, 3, 5],
                'service_minutes' => 15,
                'payment_terms' => 'credit',
                'is_active' => true,
            ])
            ->call('create')
            ->assertHasNoFormErrors();

        $customer = Customer::query()->where('code', 'C-100')->sole();
        $this->assertSame($tenant->id, $customer->tenant_id);
        $this->assertSame([1, 3, 5], array_map('intval', $customer->delivery_days));
    }

    public function test_customer_code_uniqueness_is_tenant_scoped(): void
    {
        $a = $this->makeTenant();
        $b = $this->makeTenant();
        $this->actAsTenant($b);
        Customer::create(['code' => 'SAME', 'name' => 'B']);

        $admin = $this->makeUser($a);
        $this->actingAs($admin);
        $this->actAsTenant($a);
        Filament::setCurrentPanel('app');

        Livewire::test(CreateCustomer::class)
            ->fillForm(['code' => 'SAME', 'name' => 'A', 'service_minutes' => 10, 'payment_terms' => 'cash'])
            ->call('create')
            ->assertHasNoFormErrors();

        Livewire::test(CreateCustomer::class)
            ->fillForm(['code' => 'SAME', 'name' => 'A2', 'service_minutes' => 10, 'payment_terms' => 'cash'])
            ->call('create')
            ->assertHasFormErrors(['code' => 'unique']);
    }
}
