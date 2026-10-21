<?php

namespace Tests\Feature\Wms;

use App\Enums\ReasonKind;
use App\Filament\App\Pages\WmsDashboard;
use App\Filament\App\Resources\Wms\Counts\CountSessionResource;
use App\Filament\App\Resources\Wms\Counts\Pages\ViewCountSession;
use App\Filament\App\Resources\Wms\Locations\LocationResource;
use App\Filament\App\Resources\Wms\Locations\Pages\ListLocations;
use App\Filament\App\Resources\Wms\Movements\StockMovementResource;
use App\Filament\App\Resources\Wms\PickLists\Pages\ViewPickList;
use App\Filament\App\Resources\Wms\PickLists\PickListResource;
use App\Filament\App\Resources\Wms\Receipts\Pages\CreateReceipt;
use App\Filament\App\Resources\Wms\Receipts\Pages\ViewReceipt;
use App\Filament\App\Resources\Wms\Receipts\ReceiptResource;
use App\Filament\App\Resources\Wms\Receipts\RelationManagers\LinesRelationManager;
use App\Filament\App\Resources\Wms\Stock\Pages\ListStockLevels;
use App\Filament\App\Resources\Wms\Stock\StockLevelResource;
use App\Filament\App\Resources\Wms\Tasks\WarehouseTaskResource;
use App\Models\Customer;
use App\Models\Driver;
use App\Models\Item;
use App\Models\Reason;
use App\Models\Tenant;
use App\Models\User;
use App\Models\Vehicle;
use App\Models\Warehouse;
use App\Models\Wms\Location;
use App\Models\Wms\Receipt;
use App\Models\Wms\StockLevel;
use App\Models\Wms\StockMovement;
use App\Models\Wms\WarehouseTask;
use App\Services\Orders\OrderService;
use App\Services\Routing\PlanningService;
use App\Services\Wms\CountService;
use App\Services\Wms\PickingService;
use App\Services\Wms\ReceivingService;
use App\Services\Wms\StockService;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class WmsPanelTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $tenant;

    private User $admin;

    private Warehouse $wh;

    private Location $bin;

    private Item $item;

    protected function setUp(): void
    {
        parent::setUp();
        config(['integrations.routing.vroom_url' => null, 'integrations.routing.osrm_url' => null]);

        $this->tenant = $this->makeTenant();
        $this->admin = $this->makeUser($this->tenant);
        $this->actAsTenant($this->tenant);
        Filament::setCurrentPanel('app');

        $this->wh = Warehouse::create(['code' => 'W1', 'name' => 'Main', 'lat' => 40.38, 'lng' => 49.85]);
        $this->bin = Location::create(['warehouse_id' => $this->wh->id, 'code' => 'A-01-1', 'type' => 'pick', 'walk_sequence' => 1]);
        $this->item = Item::create(['sku' => 'WATER', 'name' => 'Su 0.5L', 'weight_kg' => 0.5]);
    }

    private function receipt(): Receipt
    {
        return app(ReceivingService::class)->create(['warehouse_id' => $this->wh->id, 'supplier_name' => 'Sirab',
            'lines' => [['item_id' => $this->item->id, 'expected_qty' => 10]]]);
    }

    public function test_admin_can_open_every_wms_page(): void
    {
        app(StockService::class)->receive($this->item, $this->bin, 5, null);
        $receipt = $this->receipt();
        $count = app(CountService::class)->open($this->wh->id, null);
        $this->actingAs($this->admin);

        foreach ([LocationResource::class, StockLevelResource::class, StockMovementResource::class, ReceiptResource::class,
            WarehouseTaskResource::class, PickListResource::class, CountSessionResource::class] as $resource) {
            $this->get($resource::getUrl('index'))->assertOk();
        }
        $this->get(LocationResource::getUrl('create'))->assertOk();
        $this->get(LocationResource::getUrl('edit', ['record' => $this->bin]))->assertOk();
        $this->get(ReceiptResource::getUrl('create'))->assertOk();
        $this->get(ReceiptResource::getUrl('view', ['record' => $receipt]))->assertOk()->assertSee('Sirab');
        $this->get(CountSessionResource::getUrl('create'))->assertOk();
        $this->get(CountSessionResource::getUrl('view', ['record' => $count]))->assertOk();
        $this->get(WmsDashboard::getUrl())->assertOk();
    }

    public function test_warehouse_worker_permissions(): void
    {
        $worker = $this->makeUser($this->tenant, ['warehouse_worker']);
        $this->actingAs($worker);
        $this->get(WarehouseTaskResource::getUrl('index'))->assertOk();
        $this->get(PickListResource::getUrl('index'))->assertOk();
        $this->get(LocationResource::getUrl('index'))->assertOk();
        $this->assertSame(403, $this->get(LocationResource::getUrl('create'))->status(), 'loc create');
        $this->assertSame(403, $this->get(CountSessionResource::getUrl('create'))->status(), 'count create');

    }

    public function test_driver_role_is_denied_everywhere(): void
    {
        $driver = $this->makeUser($this->tenant, ['driver']);
        $this->actingAs($driver);
        foreach ([LocationResource::class, StockLevelResource::class, ReceiptResource::class, WarehouseTaskResource::class, PickListResource::class] as $resource) {
            $this->assertSame(403, $this->get($resource::getUrl('index'))->status(), $resource);
        }
        $this->assertSame(403, $this->get(WmsDashboard::getUrl())->status(), 'dashboard');
    }

    public function test_other_tenants_receipt_is_not_found(): void
    {
        $receipt = $this->receipt();
        $other = $this->makeTenant();
        $this->actingAs($this->makeUser($other))
            ->get(ReceiptResource::getUrl('view', ['record' => $receipt]))->assertNotFound();
    }

    public function test_location_generator_builds_s_shaped_walk(): void
    {
        $this->actingAs($this->admin);

        Livewire::test(ListLocations::class)
            ->callAction('generate', ['warehouse_id' => $this->wh->id, 'prefix' => '', 'aisles' => 'B-C', 'racks' => 2, 'levels' => 1, 'type' => 'storage', 'start' => 100])
            ->assertNotified();

        $codes = Location::query()->where('code', 'like', 'B-%')->orWhere('code', 'like', 'C-%')->orderBy('walk_sequence')->pluck('code')->all();
        $this->assertSame(['B-01-1', 'B-02-1', 'C-02-1', 'C-01-1'], $codes);
        $this->assertSame(101, Location::query()->where('code', 'B-01-1')->value('walk_sequence'));
    }

    public function test_stock_adjust_action_writes_movement(): void
    {
        app(StockService::class)->receive($this->item, $this->bin, 5, null);
        $level = StockLevel::sole();
        $reason = Reason::query()->ofKind(ReasonKind::StockAdjustment)->first();
        $this->actingAs($this->admin);

        Livewire::test(ListStockLevels::class)
            ->callTableAction('adjust', $level, ['quantity' => 3, 'reason_id' => $reason->id])
            ->assertNotified();

        $this->assertEquals(3.0, $level->fresh()->quantity);
        $this->assertSame(1, StockMovement::query()->where('type', 'adjust')->where('reason_id', $reason->id)->count());
    }

    public function test_receipt_create_receive_close_creates_putaway(): void
    {
        $storage = Location::create(['warehouse_id' => $this->wh->id, 'code' => 'R-01', 'type' => 'storage', 'walk_sequence' => 5]);
        $this->actingAs($this->admin);

        Livewire::test(CreateReceipt::class)
            ->fillForm([
                'warehouse_id' => $this->wh->id, 'supplier_name' => 'Sirab', 'expected_at' => today()->toDateString(),
                'lines' => [['item_id' => $this->item->id, 'expected_qty' => 10]],
            ])
            ->call('create')->assertHasNoFormErrors();

        $receipt = Receipt::sole();
        $line = $receipt->lines()->first();

        Livewire::test(LinesRelationManager::class, ['ownerRecord' => $receipt, 'pageClass' => ViewReceipt::class])
            ->callTableAction('receive', $line, ['qty' => 10, 'damaged' => 0])
            ->assertNotified();
        $this->assertEquals(10.0, $line->fresh()->received_qty);

        Livewire::test(ViewReceipt::class, ['record' => $receipt->getRouteKey()])
            ->callAction('close')->assertNotified();

        $this->assertSame('received', $receipt->fresh()->status);
        $task = WarehouseTask::query()->where('receipt_id', $receipt->id)->sole();
        $this->assertSame($storage->id, $task->to_location_id);
    }

    public function test_pick_list_view_confirms_pick_to_staging(): void
    {
        app(StockService::class)->receive($this->item, $this->bin, 30, null);
        Customer::create(['code' => 'C1', 'name' => 'Shop', 'lat' => 40.39, 'lng' => 49.86]);
        $order = app(OrderService::class)->upsert(['customer_code' => 'C1', 'warehouse_code' => 'W1', 'lines' => [['sku' => 'WATER', 'quantity' => 12]]], 'erp')[0];
        $trip = app(PlanningService::class)->createTrip(today(), $this->wh, Vehicle::create(['plate' => '10-AA-001']), Driver::create(['code' => 'D1', 'name' => 'D']), [$order->id]);
        $list = app(PickingService::class)->createForTrip($trip);
        $this->actingAs($this->admin);

        $this->get(PickListResource::getUrl('view', ['record' => $list]))->assertOk()->assertSee('A-01-1');

        $key = $this->bin->id.'-'.$this->item->id.'-0';
        Livewire::test(ViewPickList::class, ['record' => $list->getRouteKey()])
            ->callAction('pickGroup', ['qty' => 12], ['key' => $key])
            ->assertNotified();

        $this->assertEquals(12.0, StockLevel::query()->where('location_id', $list->staging_location_id)->value('quantity'));
        $this->assertSame('picked', $list->fresh()->status);

        Livewire::test(ViewPickList::class, ['record' => $list->getRouteKey()])
            ->callAction('loadAll')->assertNotified();
        $this->assertSame('loaded', $list->fresh()->status);
    }

    public function test_count_session_completion_posts_difference(): void
    {
        app(StockService::class)->receive($this->item, $this->bin, 10, null);
        $session = app(CountService::class)->open($this->wh->id, null, blind: false);
        app(CountService::class)->count($session, $this->bin, $this->item, 7, null, null);
        $this->actingAs($this->admin);

        Livewire::test(ViewCountSession::class, ['record' => $session->getRouteKey()])
            ->callAction('complete', ['zero_uncounted' => false])
            ->assertNotified();

        $this->assertSame('completed', $session->fresh()->status);
        $this->assertEquals(7.0, StockLevel::query()->where('location_id', $this->bin->id)->value('quantity'));
    }
}
