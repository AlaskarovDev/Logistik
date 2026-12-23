<?php

namespace Tests\Feature\Wms;

use App\Enums\OrderStatus;
use App\Models\Customer;
use App\Models\Driver;
use App\Models\Item;
use App\Models\Order;
use App\Models\Trip;
use App\Models\Vehicle;
use App\Models\Warehouse;
use App\Models\Wms\Location;
use App\Models\Wms\LocationItem;
use App\Models\Wms\StockLevel;
use App\Models\Wms\StockMovement;
use App\Models\Wms\WarehouseTask;
use App\Services\Orders\OrderService;
use App\Services\Routing\PlanningException;
use App\Services\Routing\PlanningService;
use App\Services\Wms\CountService;
use App\Services\Wms\PickingService;
use App\Services\Wms\ReceivingService;
use App\Services\Wms\ReplenishmentService;
use App\Services\Wms\StockException;
use App\Services\Wms\StockService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class WmsServicesTest extends TestCase
{
    use RefreshDatabase;

    private Warehouse $wh;

    private Location $pickA;

    private Location $pickB;

    private Location $reserve;

    private Item $milk;

    private Item $water;

    protected function setUp(): void
    {
        parent::setUp();
        config(['integrations.routing.vroom_url' => null, 'integrations.routing.osrm_url' => null]);
        $this->actAsTenant($this->makeTenant());

        $this->wh = Warehouse::create(['code' => 'W1', 'name' => 'Main', 'lat' => 40.38, 'lng' => 49.85]);
        $this->pickA = Location::create(['warehouse_id' => $this->wh->id, 'code' => 'A-01', 'type' => 'pick', 'walk_sequence' => 1]);
        $this->pickB = Location::create(['warehouse_id' => $this->wh->id, 'code' => 'A-02', 'type' => 'pick', 'walk_sequence' => 2]);
        $this->reserve = Location::create(['warehouse_id' => $this->wh->id, 'code' => 'R-01', 'type' => 'storage', 'walk_sequence' => 10]);
        $this->milk = Item::create(['sku' => 'MILK', 'name' => 'Süd 1L', 'track_lots' => true, 'track_expiry' => true, 'weight_kg' => 1]);
        $this->water = Item::create(['sku' => 'WATER', 'name' => 'Su 0.5L', 'weight_kg' => 0.5]);
    }

    private function stock(): StockService
    {
        return app(StockService::class);
    }

    private function seedStock(Item $item, Location $loc, float $qty, ?string $lot = null, ?string $expiry = null): void
    {
        $this->stock()->receive($item, $loc, $qty, $this->stock()->lot($item, $lot, $expiry));
    }

    private function tripWith(array $lines): Trip
    {
        Customer::firstOrCreate(['code' => 'C1'], ['name' => 'Shop', 'lat' => 40.39, 'lng' => 49.86]);
        $order = app(OrderService::class)->upsert(['customer_code' => 'C1', 'warehouse_code' => 'W1', 'lines' => $lines], 'erp')[0];
        $vehicle = Vehicle::create(['plate' => '10-ZZ-'.rand(100, 999), 'capacity_kg' => 1000]);
        $driver = Driver::create(['code' => 'D'.rand(100, 999), 'name' => 'Driver']);

        return app(PlanningService::class)->createTrip(today(), $this->wh, $vehicle, $driver, [$order->id]);
    }

    public function test_receiving_validates_and_generates_directed_putaway(): void
    {
        $service = app(ReceivingService::class);
        LocationItem::create(['location_id' => $this->pickA->id, 'item_id' => $this->water->id, 'min_qty' => 10, 'max_qty' => 100]);
        $receipt = $service->create(['warehouse_id' => $this->wh->id, 'supplier_name' => 'Sirab', 'lines' => [
            ['item_id' => $this->water->id, 'expected_qty' => 50],
            ['item_id' => $this->milk->id, 'expected_qty' => 20],
        ]]);
        [$waterLine, $milkLine] = $receipt->lines->all();

        try {
            $service->receiveLine($milkLine, 20);
            $this->fail('lot required');
        } catch (StockException $e) {
            $this->assertSame('lot_required', $e->errorCode);
        }
        try {
            $service->receiveLine($waterLine, 60);
            $this->fail('over receipt beyond 10% tolerance');
        } catch (StockException $e) {
            $this->assertSame('over_receipt', $e->errorCode);
        }

        $service->receiveLine($waterLine, 48, damaged: 2);
        $service->receiveLine($milkLine, 20, lotNo: 'L-1', expiry: today()->addDays(10)->toDateString());
        $service->close($receipt->fresh());

        $tasks = WarehouseTask::query()->where('receipt_id', $receipt->id)->get()->keyBy('item_id');
        $this->assertSame($this->pickA->id, $tasks[$this->water->id]->to_location_id, 'fixed pick face first');
        $this->assertSame($this->reserve->id, $tasks[$this->milk->id]->to_location_id, 'then an empty storage bin');
        $this->assertSame(1, StockLevel::query()->where('status', 'damaged')->count());

        foreach ($tasks as $task) {
            $service->confirmMoveTask($task, null, null, null);
        }
        $this->assertSame('closed', $receipt->fresh()->status);
        $this->assertEquals(48.0, StockLevel::query()->where('location_id', $this->pickA->id)->value('quantity'));
        $this->assertSame(0.0, (float) StockLevel::query()->where('location_id', $this->stock()->systemLocation($this->wh->id, 'receiving')->id)->sum('quantity'));
    }

    public function test_fefo_allocation_skips_expired_and_reports_shortage(): void
    {
        $this->seedStock($this->milk, $this->pickB, 10, 'LATE', today()->addDays(30)->toDateString());
        $this->seedStock($this->milk, $this->reserve, 5, 'EARLY', today()->addDays(3)->toDateString());
        $this->seedStock($this->milk, $this->pickA, 50, 'EXPIRED', today()->subDay()->toDateString());

        $trip = $this->tripWith([['sku' => 'MILK', 'quantity' => 20]]);
        $list = app(PickingService::class)->createForTrip($trip);

        $tasks = $list->tasks()->with('lot')->get();
        $allocated = $tasks->mapWithKeys(fn ($t) => [$t->lot?->lot_no ?? 'SHORT' => $t->quantity])->all();
        $this->assertEquals(['EARLY' => 5.0, 'LATE' => 10.0, 'SHORT' => 5.0], $allocated, 'earliest expiry first, expired lot skipped');
        $this->assertSame(['LATE', 'EARLY', null], $tasks->map(fn ($t) => $t->lot?->lot_no)->all(), 'tasks follow the walk path (A-02 before R-01)');
        $this->assertSame('short', $tasks->last()->status);
        $this->assertEquals(5.0, StockLevel::query()->where('location_id', $this->reserve->id)->value('reserved_qty'));
        $this->assertSame(OrderStatus::Picking, Order::sole()->status);
    }

    public function test_pick_load_and_depart(): void
    {
        $this->seedStock($this->water, $this->pickA, 30);
        $trip = $this->tripWith([['sku' => 'WATER', 'quantity' => 24]]);
        $picking = app(PickingService::class);
        $list = $picking->createForTrip($trip);
        $planning = app(PlanningService::class);
        $planning->markReady($trip->fresh());

        try {
            $planning->start($trip->fresh());
            $this->fail('cannot depart before loading');
        } catch (PlanningException) {
        }

        $picking->confirmPick($list->tasks()->first(), 24, null);
        $this->assertSame(OrderStatus::Picked, Order::sole()->status);
        $this->assertSame('picked', $list->fresh()->status);
        $this->assertEquals(6.0, StockLevel::query()->where('location_id', $this->pickA->id)->value('quantity'));

        $picking->loadAll($list->fresh());
        $this->assertSame(OrderStatus::Loaded, Order::sole()->status);
        $this->assertSame('loaded', $list->fresh()->status);
        $this->assertSame(0.0, (float) StockLevel::query()->where('location_id', $list->staging_location_id)->sum('quantity'));
        $this->assertSame(1, StockMovement::query()->where('type', 'ship')->count());

        $planning->start($trip->fresh());
        $this->assertSame(OrderStatus::InTransit, Order::sole()->status);
    }

    public function test_short_pick_releases_reservation_and_records_picked_qty(): void
    {
        $this->seedStock($this->water, $this->pickA, 30);
        $trip = $this->tripWith([['sku' => 'WATER', 'quantity' => 24]]);
        $list = app(PickingService::class)->createForTrip($trip);

        app(PickingService::class)->confirmPick($list->tasks()->first(), 20, null);

        $task = $list->tasks()->first();
        $this->assertSame('short', $task->status);
        $this->assertEquals(20.0, Order::sole()->lines()->first()->picked_qty);
        $this->assertEquals(0.0, StockLevel::query()->where('location_id', $this->pickA->id)->value('reserved_qty'));
    }

    public function test_removing_an_order_during_picking_returns_stock(): void
    {
        $this->seedStock($this->water, $this->pickA, 30);
        $this->seedStock($this->water, $this->pickB, 30);
        $trip = $this->tripWith([['sku' => 'WATER', 'quantity' => 40]]);
        $list = app(PickingService::class)->createForTrip($trip);
        app(PickingService::class)->confirmPick($list->tasks()->first(), 30, null);

        app(PlanningService::class)->removeOrder(Order::sole());

        $this->assertSame(OrderStatus::New, Order::sole()->status);
        $this->assertSame(0.0, (float) StockLevel::query()->sum('reserved_qty'));
        $move = WarehouseTask::query()->where('type', 'move')->sole();
        $this->assertSame($this->pickA->id, $move->to_location_id);
        app(ReceivingService::class)->confirmMoveTask($move, null, null, null);
        $this->assertEquals(30.0, StockLevel::query()->where('location_id', $this->pickA->id)->value('quantity'));
    }

    public function test_count_posts_differences_and_ledger_is_immutable(): void
    {
        $this->seedStock($this->water, $this->pickA, 10);
        $service = app(CountService::class);
        $session = $service->open($this->wh->id, [$this->pickA->id, $this->pickB->id]);
        $this->assertCount(1, $session->lines);

        $service->count($session, $this->pickA, $this->water, 8, null, null);
        $service->count($session, $this->pickB, $this->water, 3, null, null); // found stock
        $this->assertSame(2, $service->complete($session->fresh()));

        $this->assertEquals(8.0, StockLevel::query()->where('location_id', $this->pickA->id)->value('quantity'));
        $this->assertEquals(3.0, StockLevel::query()->where('location_id', $this->pickB->id)->value('quantity'));

        $movement = StockMovement::query()->where('type', 'count')->first();
        $movement->quantity = 999;
        $this->assertFalse($movement->save());
    }

    public function test_replenishment_creates_tasks_from_reserve(): void
    {
        LocationItem::create(['location_id' => $this->pickA->id, 'item_id' => $this->water->id, 'min_qty' => 10, 'max_qty' => 40]);
        $this->seedStock($this->water, $this->pickA, 4);
        $this->seedStock($this->water, $this->reserve, 100);

        $this->assertSame(1, app(ReplenishmentService::class)->run());
        $this->assertSame(0, app(ReplenishmentService::class)->run(), 'no duplicate while a task is open');

        $task = WarehouseTask::query()->where('type', 'replenish')->sole();
        $this->assertEquals(36.0, $task->quantity);
        app(ReceivingService::class)->confirmMoveTask($task, null, null, null);
        $this->assertEquals(40.0, StockLevel::query()->where('location_id', $this->pickA->id)->value('quantity'));
        $this->assertEquals(0.0, StockLevel::query()->where('location_id', $this->reserve->id)->value('reserved_qty'));
    }

    public function test_cannot_take_more_than_free_stock(): void
    {
        $this->seedStock($this->water, $this->pickA, 5);
        $this->expectException(StockException::class);
        $this->stock()->move($this->water, $this->pickA, $this->pickB, 6, null);
    }

    private function dispatchLoaded(Trip $trip): void
    {
        $picking = app(PickingService::class);
        $list = $picking->createForTrip($trip->fresh());
        app(PlanningService::class)->markReady($trip->fresh());
        foreach ($list->tasks()->get() as $task) {
            $picking->confirmPick($task, $task->quantity, null);
        }
        $picking->loadAll($list->fresh());
    }

    public function test_undelivered_goods_come_back_as_a_return_receipt(): void
    {
        $this->seedStock($this->water, $this->pickA, 30);
        $this->seedStock($this->milk, $this->pickB, 10, 'L1', today()->addDays(30)->toDateString());
        $trip = $this->tripWith([['sku' => 'WATER', 'quantity' => 24], ['sku' => 'MILK', 'quantity' => 10]]);
        $this->dispatchLoaded($trip);
        $planning = app(PlanningService::class);
        $planning->start($trip->fresh());

        // 20 of 24 waters handed over, no milk.
        $order = Order::sole();
        foreach ($order->lines()->get() as $line) {
            $line->update(['delivered_qty' => $line->sku === 'WATER' ? 20 : 0]);
        }
        app(OrderService::class)->transition($order, OrderStatus::PartiallyDelivered);
        $trip->stops()->update(['status' => 'partial']);
        $planning->complete($trip->fresh());

        $receipt = \App\Models\Wms\Receipt::query()->where('source', 'trip_return')->sole();
        $this->assertSame($trip->number, $receipt->external_id);
        $lines = $receipt->lines()->with('item')->get()->mapWithKeys(fn ($l) => [$l->item->sku => [$l->expected_qty, $l->lot_no]])->all();
        $this->assertEquals(['WATER' => [4.0, null], 'MILK' => [10.0, 'L1']], $lines);
        $this->assertEquals([4.0, 10.0], $order->lines()->pluck('returned_qty')->all());

        // Nothing is in stock until the warehouse has counted it in.
        $this->assertEquals(6.0, StockLevel::query()->where('item_id', $this->water->id)->sum('quantity'));
        $receiving = app(ReceivingService::class);
        foreach ($receipt->lines as $line) {
            $receiving->receiveLine($line, $line->expected_qty);
        }
        $receiving->close($receipt->fresh());
        $this->assertEquals(10.0, StockLevel::query()->where('item_id', $this->water->id)->sum('quantity'));
        $this->assertEquals(10.0, StockLevel::query()->where('item_id', $this->milk->id)->sum('quantity'));
    }

    public function test_collected_returns_are_expected_at_the_warehouse_and_full_delivery_leaves_nothing(): void
    {
        $this->seedStock($this->water, $this->pickA, 30);
        $trip = $this->tripWith([['sku' => 'WATER', 'quantity' => 5]]);
        $this->dispatchLoaded($trip);
        $planning = app(PlanningService::class);
        $planning->backToDraft($trip->fresh());
        $return = app(OrderService::class)->upsert(['customer_code' => 'C1', 'type' => 'return', 'lines' => [['sku' => 'WATER', 'quantity' => 3]]], 'erp')[0];
        $planning->addOrders($trip->fresh(), [$return->id]);
        $planning->markReady($trip->fresh());
        $planning->start($trip->fresh());
        foreach (Order::query()->with('lines')->get() as $order) {
            $order->lines->each(fn ($l) => $l->update(['delivered_qty' => $l->quantity]));
            app(OrderService::class)->transition($order, OrderStatus::Delivered);
        }
        $trip->stops()->update(['status' => 'completed']);
        $planning->complete($trip->fresh());

        $receipt = \App\Models\Wms\Receipt::query()->where('source', 'trip_return')->sole();
        $this->assertEquals([3.0], $receipt->lines()->pluck('expected_qty')->all());
    }

    public function test_order_removed_after_loading_is_received_again(): void
    {
        $this->seedStock($this->water, $this->pickA, 30);
        $trip = $this->tripWith([['sku' => 'WATER', 'quantity' => 24]]);
        $this->dispatchLoaded($trip);

        app(PlanningService::class)->cancel($trip->fresh());

        $receipt = \App\Models\Wms\Receipt::query()->where('source', 'trip_return')->sole();
        $this->assertEquals([24.0], $receipt->lines()->pluck('expected_qty')->all());
        $this->assertSame(OrderStatus::New, Order::sole()->status);
    }
}
