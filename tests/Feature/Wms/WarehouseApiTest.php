<?php

namespace Tests\Feature\Wms;

use App\Enums\OrderStatus;
use App\Models\ApiClient;
use App\Models\Customer;
use App\Models\Driver;
use App\Models\Item;
use App\Models\Order;
use App\Models\Tenant;
use App\Models\Vehicle;
use App\Models\Warehouse;
use App\Models\Wms\Location;
use App\Models\Wms\Receipt;
use App\Models\Wms\StockLevel;
use App\Services\Orders\OrderService;
use App\Services\Routing\PlanningService;
use App\Services\Wms\CountService;
use App\Services\Wms\PickingService;
use App\Services\Wms\StockService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class WarehouseApiTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $tenant;

    private Warehouse $wh;

    private Location $bin;

    private Item $item;

    protected function setUp(): void
    {
        parent::setUp();
        config(['integrations.routing.vroom_url' => null, 'integrations.routing.osrm_url' => null]);
        $this->tenant = $this->makeTenant();
        $this->makeUser($this->tenant, ['warehouse_worker'], ['email' => 'picker@test.az']);
        $this->actAsTenant($this->tenant);
        $this->wh = Warehouse::create(['code' => 'W1', 'name' => 'Main', 'lat' => 40.38, 'lng' => 49.85]);
        $this->bin = Location::create(['warehouse_id' => $this->wh->id, 'code' => 'A-01', 'type' => 'pick', 'walk_sequence' => 1]);
        $this->item = Item::create(['sku' => 'COLA', 'name' => 'Cola 1L', 'barcode' => '4760000000123']);
        $this->item->units()->create(['unit' => 'qutu', 'factor' => 12, 'barcode' => '14760000000120']);
        app(StockService::class)->receive($this->item, $this->bin, 100, null);
        $this->actAsTenant(null);
    }

    private function token(): string
    {
        return $this->postJson('/api/mobile/v1/auth/login', ['email' => 'picker@test.az', 'password' => 'Secret-Pass-123', 'device_id' => 'scanner-1'])
            ->assertOk()->assertJsonPath('apps.warehouse', true)->json('token');
    }

    private function h(string $token): array
    {
        return ['Authorization' => "Bearer {$token}", 'Accept' => 'application/json'];
    }

    public function test_scan_resolves_bins_items_and_case_barcodes_within_tenant(): void
    {
        $t = $this->token();
        $this->getJson('/api/mobile/v1/warehouse/scan?code=A-01', $this->h($t))->assertOk()->assertJsonPath('type', 'location');
        $this->getJson('/api/mobile/v1/warehouse/scan?code=14760000000120', $this->h($t))
            ->assertOk()->assertJsonPath('type', 'item')->assertJsonPath('data.scanned_unit', 'qutu')->assertJsonPath('data.factor', 12);

        $other = $this->makeTenant();
        $this->actAsTenant($other);
        Item::create(['sku' => 'FOREIGN', 'name' => 'Not yours', 'barcode' => '999']);
        $this->actAsTenant(null);
        $this->getJson('/api/mobile/v1/warehouse/scan?code=999', $this->h($t))->assertNotFound();
        $this->getJson('/api/mobile/v1/warehouse/scan?code=FOREIGN', $this->h($t))->assertNotFound();
    }

    public function test_pick_and_dock_load_through_the_scanner_api(): void
    {
        $this->actAsTenant($this->tenant);
        Customer::create(['code' => 'C1', 'name' => 'Shop', 'lat' => 40.39, 'lng' => 49.86]);
        $order = app(OrderService::class)->upsert(['customer_code' => 'C1', 'warehouse_code' => 'W1', 'lines' => [['sku' => 'COLA', 'quantity' => 2, 'unit' => 'qutu']]], 'erp')[0];
        $trip = app(PlanningService::class)->createTrip(today(), $this->wh, Vehicle::create(['plate' => '99-AA-999']), Driver::create(['code' => 'D', 'name' => 'D']), [$order->id]);
        $list = app(PickingService::class)->createForTrip($trip);
        $this->actAsTenant(null);

        $t = $this->token();
        $this->getJson("/api/mobile/v1/warehouse/pick-lists?warehouse_id={$this->wh->id}", $this->h($t))->assertOk()->assertJsonCount(1, 'data');
        $detail = $this->getJson("/api/mobile/v1/warehouse/pick-lists/{$list->id}", $this->h($t))->assertOk();
        $detail->assertJsonPath('data.groups.0.location', 'A-01')->assertJsonPath('data.groups.0.qty', 24);
        $taskId = $detail->json('data.groups.0.tasks.0.id');

        $uuid = (string) Str::uuid();
        $this->postJson("/api/mobile/v1/warehouse/tasks/{$taskId}/confirm", ['client_uuid' => $uuid, 'qty' => 24, 'from_location_code' => 'B-99'], $this->h($t))
            ->assertStatus(409)->assertJsonPath('error.code', 'wrong_location');
        $this->postJson("/api/mobile/v1/warehouse/tasks/{$taskId}/confirm", ['client_uuid' => $uuid, 'qty' => 24, 'from_location_code' => 'A-01'], $this->h($t))
            ->assertOk()->assertJsonPath('data.status', 'done');
        $this->postJson("/api/mobile/v1/warehouse/tasks/{$taskId}/confirm", ['client_uuid' => $uuid, 'qty' => 24], $this->h($t))->assertOk(); // retry

        $this->postJson("/api/mobile/v1/warehouse/pick-lists/{$list->id}/load", ['code' => $order->number], $this->h($t))
            ->assertOk()->assertJsonPath('data.order.status', 'loaded')->assertJsonPath('data.pick_list_status', 'loaded');

        $this->actAsTenant($this->tenant);
        $this->assertSame(OrderStatus::Loaded, $order->fresh()->status);
        $this->assertEquals(76.0, StockLevel::query()->where('location_id', $this->bin->id)->value('quantity'));
    }

    public function test_receiving_and_counting_via_scanner(): void
    {
        $this->actAsTenant($this->tenant);
        $receipt = app(\App\Services\Wms\ReceivingService::class)->create(['warehouse_id' => $this->wh->id, 'lines' => [['item_id' => $this->item->id, 'expected_qty' => 10]]]);
        $session = app(CountService::class)->open($this->wh->id, null, true);
        $this->actAsTenant(null);
        $t = $this->token();

        $line = $this->getJson("/api/mobile/v1/warehouse/receipts/{$receipt->id}", $this->h($t))->assertOk()->json('data.lines.0');
        $uuid = (string) Str::uuid();
        $this->postJson("/api/mobile/v1/warehouse/receipts/{$receipt->id}/lines/{$line['id']}/receive", ['client_uuid' => $uuid, 'qty' => 10], $this->h($t))->assertOk();
        $this->postJson("/api/mobile/v1/warehouse/receipts/{$receipt->id}/lines/{$line['id']}/receive", ['client_uuid' => $uuid, 'qty' => 10], $this->h($t))
            ->assertOk()->assertJsonPath('data.received_qty', 10); // retry is not booked twice
        $this->postJson("/api/mobile/v1/warehouse/receipts/{$receipt->id}/close", [], $this->h($t))->assertOk()->assertJsonPath('data.status', 'received');
        $this->getJson("/api/mobile/v1/warehouse/tasks?warehouse_id={$this->wh->id}&type=putaway", $this->h($t))->assertOk()->assertJsonCount(1, 'data');

        $this->getJson("/api/mobile/v1/warehouse/counts/{$session->id}", $this->h($t))->assertOk()->assertJsonPath('data.lines.0.expected_qty', null);
        $this->postJson("/api/mobile/v1/warehouse/counts/{$session->id}/count", ['location_code' => 'A-01', 'item_code' => '4760000000123', 'qty' => 99], $this->h($t))
            ->assertOk()->assertJsonPath('data.counted_qty', 99);
    }

    public function test_driver_cannot_use_warehouse_api(): void
    {
        $this->actAsTenant($this->tenant);
        $this->makeUser($this->tenant, ['driver'], ['email' => 'drv@test.az']);
        $this->actAsTenant(null);
        $t = $this->postJson('/api/mobile/v1/auth/login', ['email' => 'drv@test.az', 'password' => 'Secret-Pass-123', 'device_id' => 'x'])->json('token');

        $this->getJson('/api/mobile/v1/warehouse/warehouses', $this->h($t))->assertForbidden();
    }

    public function test_erp_reads_stock_and_sends_asn(): void
    {
        $this->actAsTenant($this->tenant);
        $client = new ApiClient(['name' => 'ERP', 'scopes' => ['stock:read', 'stock:write'], 'default_source' => 'logo']);
        $key = $client->issueKey();
        $client->save();
        $this->actAsTenant(null);
        $h = ['X-Api-Key' => $key];

        $this->getJson('/api/v1/stock?warehouse_code=W1', $h)->assertOk()
            ->assertJsonPath('data.0.sku', 'COLA')->assertJsonPath('data.0.on_hand', 100)->assertJsonPath('data.0.available', 100);

        $asn = ['external_id' => 'PO-77', 'warehouse_code' => 'W1', 'supplier_name' => 'Coca-Cola', 'lines' => [['sku' => 'COLA', 'quantity' => 5, 'unit' => 'qutu']]];
        $this->postJson('/api/v1/receipts', $asn, $h)->assertCreated()->assertJsonPath('data.lines.0.expected_qty', 60);
        $this->postJson('/api/v1/receipts', ['lines' => [['sku' => 'COLA', 'quantity' => 1]]] + $asn, $h)->assertOk()->assertJsonPath('data.lines.0.expected_qty', 1);
        $this->getJson('/api/v1/receipts/external/PO-77', $h)->assertOk()->assertJsonPath('data.status', 'expected');

        $this->actAsTenant($this->tenant);
        $this->assertSame(1, Receipt::count());
        $this->tenant->update(['modules' => ['rms', 'integrations']]);
        $this->actAsTenant(null);
        $this->getJson('/api/v1/stock', $h)->assertForbidden()->assertJsonPath('error.code', 'module_disabled');
    }
}
