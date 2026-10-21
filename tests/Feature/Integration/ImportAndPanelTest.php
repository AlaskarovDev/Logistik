<?php

namespace Tests\Feature\Integration;

use App\Filament\App\Resources\ApiClients\ApiClientResource;
use App\Filament\App\Resources\ApiClients\Pages\CreateApiClient;
use App\Filament\App\Resources\Imports\ImportJobResource;
use App\Filament\App\Resources\IntegrationLogs\IntegrationLogResource;
use App\Filament\App\Resources\Orders\OrderResource;
use App\Filament\App\Resources\Orders\Pages\CreateOrder;
use App\Filament\App\Resources\Webhooks\WebhookEndpointResource;
use App\Models\ApiClient;
use App\Models\Customer;
use App\Models\ImportJob;
use App\Models\Item;
use App\Models\Order;
use App\Services\Import\ImportService;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Writer\XLSX\Writer;
use Tests\TestCase;

class ImportAndPanelTest extends TestCase
{
    use RefreshDatabase;

    public function test_admin_can_open_phase1_pages(): void
    {
        $tenant = $this->makeTenant();
        $admin = $this->makeUser($tenant);
        $this->actingAs($admin);

        foreach ([OrderResource::class, ApiClientResource::class, WebhookEndpointResource::class, ImportJobResource::class, IntegrationLogResource::class] as $resource) {
            $this->get($resource::getUrl('index', panel: 'app'))->assertOk();
        }
        $this->get(OrderResource::getUrl('create', panel: 'app'))->assertOk();
        $this->get(route('imports.template', 'orders'))->assertOk()->assertDownload('qsl-template-orders.xlsx');
    }

    public function test_dispatcher_cannot_manage_api_keys(): void
    {
        $tenant = $this->makeTenant();
        $this->actingAs($this->makeUser($tenant, ['dispatcher']));

        $this->get(ApiClientResource::getUrl('index', panel: 'app'))->assertForbidden();
        $this->get(OrderResource::getUrl('index', panel: 'app'))->assertOk();
    }

    public function test_manual_order_is_created_through_the_form(): void
    {
        $tenant = $this->makeTenant();
        $admin = $this->makeUser($tenant);
        $this->actingAs($admin);
        $this->actAsTenant($tenant);
        Filament::setCurrentPanel('app');

        $customer = Customer::create(['code' => 'C1', 'name' => 'Market']);
        $item = Item::create(['sku' => 'S1', 'name' => 'Su', 'weight_kg' => 0.5, 'price' => 1.2]);

        Livewire::test(CreateOrder::class)
            ->fillForm([
                'customer_id' => $customer->id,
                'type' => 'delivery',
                'payment_method' => 'cash',
                'delivery_date' => now()->addDay()->toDateString(),
                'lines' => [['item_id' => $item->id, 'unit' => 'ədəd', 'quantity' => 10, 'unit_price' => 1.2]],
            ])
            ->call('create')
            ->assertHasNoFormErrors();

        $order = Order::sole();
        $this->assertSame('manual', $order->source);
        $this->assertEquals(12.0, (float) $order->total_amount);
        $this->assertEquals(5.0, $order->total_weight_kg);
        $this->assertEquals(12.0, (float) $order->cod_amount);
    }

    public function test_api_key_is_hashed_and_shown_once(): void
    {
        $tenant = $this->makeTenant();
        $this->actingAs($this->makeUser($tenant));
        $this->actAsTenant($tenant);
        Filament::setCurrentPanel('app');

        Livewire::test(CreateApiClient::class)
            ->fillForm(['name' => 'Logo', 'default_source' => 'logo', 'scopes' => ['orders:write'], 'is_active' => true])
            ->call('create')
            ->assertHasNoFormErrors()
            ->assertNotified();

        $client = ApiClient::sole();
        $this->assertSame(64, strlen($client->key_hash));
        $this->assertArrayNotHasKey('key_hash', $client->toArray());
    }

    public function test_excel_order_import_groups_lines_and_dry_run_writes_nothing(): void
    {
        $tenant = $this->makeTenant();
        $this->actAsTenant($tenant);
        $path = tempnam(sys_get_temp_dir(), 'imp').'.xlsx';

        $writer = new Writer;
        $writer->openToFile($path);
        $writer->addRow(Row::fromValues(['Sifariş nömrəsi', 'Müştəri kodu', 'Müştəri adı', 'Məhsul kodu', 'Miqdar', 'Qiymət']));
        $writer->addRow(Row::fromValues(['S-1', 'C-9', 'Araz #5', 'A1', 2, 1.5]));
        $writer->addRow(Row::fromValues(['S-1', 'C-9', 'Araz #5', 'A2', 3, 2]));
        $writer->addRow(Row::fromValues(['S-2', 'C-9', 'Araz #5', 'A1', 0, 1])); // invalid quantity
        $writer->close();

        $service = app(ImportService::class);

        $dry = ImportJob::create(['type' => 'orders', 'file_path' => 'x', 'original_name' => 'o.xlsx', 'dry_run' => true]);
        $service->run($dry, $path);
        $dry->refresh();
        $this->assertSame('completed', $dry->status);
        $this->assertSame([1, 1], [$dry->created_count, $dry->failed_count]);
        $this->assertSame(0, Order::count(), 'dry run must not persist');

        $real = ImportJob::create(['type' => 'orders', 'file_path' => 'x', 'original_name' => 'o.xlsx']);
        $service->run($real, $path);
        $order = Order::with('lines')->sole();
        $this->assertSame('S-1', $order->number);
        $this->assertCount(2, $order->lines);
        $this->assertEquals(9.0, (float) $order->total_amount);
        $this->assertSame('Araz #5', $order->customer->name);
        $this->assertSame('excel', $order->source);
    }

    public function test_customer_import_from_csv_with_semicolons(): void
    {
        $tenant = $this->makeTenant();
        $this->actAsTenant($tenant);
        $path = tempnam(sys_get_temp_dir(), 'imp');
        file_put_contents($path, "Kod;Ad;Enlik (lat);Uzunluq (lng);Çatdırılma günləri (1-7)\nK1;Market Bir;40,41;49,87;1,3,5\n");

        $job = ImportJob::create(['type' => 'customers', 'file_path' => 'x', 'original_name' => 'c.csv']);
        app(ImportService::class)->run($job, $path);

        $customer = Customer::sole();
        $this->assertSame([1, 3, 5], $customer->delivery_days);
        $this->assertEqualsWithDelta(40.41, $customer->lat, 0.0001);
    }
}
