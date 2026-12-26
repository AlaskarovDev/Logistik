<?php

namespace Tests\Feature\Finax;

use App\Enums\OrderStatus;
use App\Models\FuelLog;
use App\Models\Order;
use App\Models\TripExpense;
use App\Services\Costs\TripEconomics;
use App\Services\Fleet\FleetService;
use App\Services\Orders\OrderService;
use App\Services\Routing\PlanningService;
use App\Services\Wms\ReceivingService;
use App\Models\Wms\Receipt;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class WebhookPayloadTest extends TestCase
{
    use FinaxFixtures, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->linkWithFinax();
    }

    protected function tearDown(): void
    {
        \Illuminate\Support\Facades\URL::forceRootUrl(null);
        parent::tearDown();
    }

    public function test_full_delivery_with_cod(): void
    {
        $this->sendItems()->assertOk();
        $trip = $this->dispatched([$this->shipment(12)]);

        $planned = $this->hooks('order.status_changed', 'ship:12')->first();
        $this->assertSame('planned', $planned['data']['status']);
        $this->assertSame($trip->number, $planned['data']['delivery']['trip']['number'], 'the planned event names the trip');

        $moving = $this->hook('order.status_changed', 'ship:12');
        $this->assertSame('in_transit', $moving['data']['status']);
        $this->assertSame(['code' => 'HR7', 'name' => 'Sürücü Nümunə'], $moving['data']['delivery']['driver']);
        $this->assertSame([], $moving['data']['delivery']['pod']);
        $this->assertStringStartsWith('https://logistic.example.test/t/', $moving['data']['delivery']['tracking_url']);
        $this->fixture('order.status_changed', $moving);
        $this->fixture('trip.dispatched', $this->hook('trip.dispatched'));

        $pod = $this->deliver($trip, ['ship:12' => ['outcome' => 'delivered']], ['amount' => 118, 'method' => 'cash']);

        $done = $this->hook('order.delivered', 'ship:12');
        $this->assertSame('delivered', $done['data']['status']);
        $this->assertSame('in_transit', $done['data']['previous_status']);
        $this->assertSame('121', $done['data']['lines'][0]['external_line_id']);
        $this->assertEquals(100, $done['data']['lines'][0]['delivered_qty']);
        $this->assertSame('sales', $done['data']['meta']['finax']['mod']);
        $this->assertSame('Qəbul Edən', $done['data']['delivery']['receiver']);
        $this->assertSame([$pod->id, true, 1], [$done['data']['delivery']['pod'][0]['id'], $done['data']['delivery']['pod'][0]['signature'], $done['data']['delivery']['pod'][0]['photos']]);
        $this->fixture('order.delivered', $done);

        $paid = $this->hook('payment.collected');
        $this->assertSame("pay_in:{$paid['data']['id']}", $paid['data']['rid']);
        $this->assertSame($trip->id, $paid['data']['trip_id']);
        $this->assertEquals(118, $paid['data']['orders'][0]['amount']);
        $this->fixture('payment.collected', $paid);
    }

    public function test_partial_failed_and_cancelled(): void
    {
        $other = ['code' => 'FXS14', 'external_id' => 's:14', 'name' => 'Pərakəndə alıcı', 'address' => 'Bakı', 'lat' => 40.42, 'lng' => 49.87];
        $trip = $this->dispatched([$this->shipment(13), $this->shipment(14, ['customer' => $other])]);
        $lines = Order::query()->fromSource('finax', 'ship:13')->first()->lines;

        $this->deliver($trip, ['ship:13' => ['outcome' => 'partial', 'lines' => [['line_id' => $lines[0]->id, 'delivered_qty' => 60]]]]);
        $partial = $this->hook('order.delivered', 'ship:13');
        $this->assertSame('partially_delivered', $partial['data']['status']);
        $this->assertEquals([60, 20], array_column($partial['data']['lines'], 'delivered_qty'));
        $this->fixture('order.delivered_partial', $partial);

        $this->deliver($trip, ['ship:14' => ['outcome' => 'failed', 'reason_code' => 'CLOSED']]);
        $failed = $this->hook('order.failed', 'ship:14');
        $this->assertSame('CLOSED', $failed['data']['failed_reason']['code']);
        $this->assertNotNull($failed['data']['delivery']['trip']);
        $this->fixture('order.failed', $failed);

        $this->api('POST', '/api/v1/orders', $this->shipment(15))->assertCreated();
        $this->api('POST', '/api/finax/cancel', ['external_id' => 'ship:15', 'kind' => 'order', 'note' => 'Səhv sənəd'])->assertOk();
        $cancelled = $this->hook('order.cancelled', 'ship:15');
        $this->assertNull($cancelled['data']['delivery']['trip']);
        $this->fixture('order.cancelled', $cancelled);
    }

    public function test_customer_without_a_map_point_is_delivered_with_the_drivers_own_position(): void
    {
        $noPoint = ['code' => 'FX40', 'external_id' => 'p:40', 'name' => 'Koordinatsız MMC', 'address' => 'Bakı, Nümunə küç. 7'];
        $trip = $this->dispatched([$this->shipment(30, ['customer' => $noPoint])]);
        $this->assertNull($trip->stops()->first()->lat);

        try {
            $this->deliver($trip, ['ship:30' => ['outcome' => 'delivered']], extra: ['lat' => null, 'lng' => null]);
            $this->fail('Without GPS the driver must not be able to confirm.');
        } catch (\App\Services\Delivery\DeliveryException) {
            $this->assertNull($this->hook('order.delivered', 'ship:30'));
        }

        $this->deliver($trip, ['ship:30' => ['outcome' => 'delivered']], extra: ['lat' => 40.41, 'lng' => 49.87]);
        $this->assertNotNull($this->hook('order.delivered', 'ship:30'));
    }

    public function test_changes_in_the_same_millisecond_keep_their_order(): void
    {
        $this->freezeTime();
        $trip = $this->dispatched([$this->shipment(16)]);
        $this->deliver($trip, ['ship:16' => ['outcome' => 'delivered']]);

        $hooks = \App\Models\WebhookDelivery::query()->where('event', 'like', 'order.%')->orderBy('id')->get()->pluck('payload');
        $times = $hooks->map(fn ($p) => [$p['data']['status'], $p['data']['delivery']['at_ms']])->unique()->values();
        $this->assertSame(['new', 'planned', 'in_transit', 'delivered'], $times->pluck(0)->all());
        $this->assertSame($times->pluck(1)->unique()->sort()->values()->all(), $times->pluck(1)->all(), 'strictly growing');
        $this->assertSame($this->hook('order.status_changed')['data']['delivery']['at_ms'], $this->hook('order.delivered')['data']['delivery']['at_ms']);
    }

    public function test_an_offline_delivery_carries_the_time_it_really_happened(): void
    {
        $this->travelTo(today()->setTime(9, 0));
        $trip = $this->dispatched([$this->shipment(17), $this->shipment(18, ['customer' => ['code' => 'FX32', 'name' => 'B', 'lat' => 40.41, 'lng' => 49.86]])]);
        $this->travelTo(today()->setTime(14, 0));

        $this->deliver($trip, ['ship:17' => ['outcome' => 'delivered']], extra: ['occurred_at' => today()->setTime(10, 30)->toIso8601String()]);
        $this->assertSame(today()->setTime(10, 30)->getTimestampMs(), $this->hook('order.delivered', 'ship:17')['data']['delivery']['at_ms']);

        // A phone whose clock is behind the departure must not make the delivery older than "in transit".
        $moving = $this->hook('order.status_changed', 'ship:18')['data']['delivery']['at_ms'];
        $this->deliver($trip, ['ship:18' => ['outcome' => 'delivered']], extra: ['occurred_at' => today()->setTime(3, 0)->toIso8601String()]);
        $this->assertSame($moving + 1, $this->hook('order.delivered', 'ship:18')['data']['delivery']['at_ms']);
    }

    public function test_money_is_divided_among_the_orders_of_a_stop(): void
    {
        $line = fn (float $qty, float $price) => [['external_line_id' => '1', 'name' => 'Mal', 'quantity' => $qty, 'unit_price' => $price]];
        $trip = $this->dispatched([
            $this->shipment(21, ['cod_amount' => 33.33, 'lines' => $line(1, 33.33)]),
            $this->shipment(22, ['cod_amount' => 100, 'lines' => $line(10, 10)]),
            $this->shipment(23, ['cod_amount' => 50, 'lines' => $line(1, 50)]),
        ]);
        $half = Order::query()->fromSource('finax', 'ship:22')->first()->lines[0]->id;
        $this->deliver($trip, [
            'ship:21' => ['outcome' => 'delivered'],
            'ship:22' => ['outcome' => 'partial', 'lines' => [['line_id' => $half, 'delivered_qty' => 5]]],
            'ship:23' => ['outcome' => 'failed', 'reason_code' => 'CLOSED'],
        ], ['amount' => 83.33, 'method' => 'cash']);

        $orders = collect($this->hook('payment.collected')['data']['orders'])->pluck('amount', 'external_id');
        $this->assertEquals(['ship:21' => 33.33, 'ship:22' => 50, 'ship:23' => 0], $orders->all());

        $split = fn (float $amount, array $cod) => (new \ReflectionMethod(\App\Services\Delivery\DeliveryService::class, 'allocate'))->invoke(
            app(\App\Services\Delivery\DeliveryService::class), $amount,
            array_map(fn ($c) => tap(new Order(['cod_amount' => $c]))->setRelation('lines', collect()), $cod),
        );
        foreach ([[10, [3.33, 3.33, 3.34]], [0.01, [5, 5, 5]], [101, [50, 50]], [7.77, [1, 2, 9]], [10, [10, 0]]] as [$amount, $cod]) {
            $this->assertEqualsWithDelta($amount, array_sum($split($amount, $cod)), 0.0001);
        }
    }

    public function test_trip_expenses_fuel_and_driver_pay(): void
    {
        $trip = $this->dispatched([$this->shipment(24)]);

        $expense = TripExpense::create(['trip_id' => $trip->id, 'type' => 'toll', 'amount' => 5, 'note' => 'Ələt yolu']);
        $first = $this->hook('trip.expense');
        $this->assertSame(["exp:{$expense->id}", $trip->id, $trip->number, 'toll', false], [$first['data']['rid'], $first['data']['trip_id'], $first['data']['trip_number'], $first['data']['type'], $first['data']['deleted']]);
        $this->fixture('trip.expense', $first);
        $expense->update(['amount' => 6.5]);
        $this->assertEquals(6.5, $this->hook('trip.expense')['data']['amount']);

        $fuel = app(FleetService::class)->recordFuel(['vehicle_id' => $this->vehicle->id, 'driver_id' => $this->driver->id, 'filled_at' => now(), 'liters' => 40, 'amount' => 48, 'station' => 'YDM 1', 'payment_method' => 'cash']);
        $this->assertSame($trip->id, $fuel->trip_id, 'linked with the trip the vehicle is on');
        $this->assertSame("fuel:{$fuel->id}", $this->hook('trip.expense')['data']['rid']);
        $this->assertEquals(48, $this->hook('trip.expense')['data']['amount']);

        $this->deliver($trip, ['ship:24' => ['outcome' => 'delivered']]);
        $before = $this->hooks('trip.expense')->count();
        app(PlanningService::class)->complete($trip->fresh());
        $pay = $this->hook('trip.expense');
        $this->assertSame($before + 1, $this->hooks('trip.expense')->count());
        $this->assertSame("pay:{$trip->id}", $pay['data']['rid']);
        $this->assertEquals(22, $pay['data']['amount']);
        $this->assertEquals(app(TripEconomics::class)->for($trip->fresh())['driver'], $pay['data']['amount']);

        $done = $this->hook('trip.completed');
        $this->assertEquals(["exp:{$expense->id}" => 6.5, "fuel:{$fuel->id}" => 48, "pay:{$trip->id}" => 22], array_column($done['data']['expenses'], 'amount', 'rid'));
        $this->assertSame('10-AB-123', $done['data']['plate']);
        $this->assertGreaterThan(0, $done['data']['km']);
        $this->assertGreaterThan($this->hook('trip.dispatched')['data']['at_ms'], $done['data']['at_ms']);
        $this->fixture('trip.completed', $done);

        // Correcting the fuel's date takes it off the trip; deleting the expense is told as well.
        $fuel->update(['filled_at' => now()->subDays(3)]);
        $this->assertNull($fuel->trip_id);
        $this->assertSame([true, "fuel:{$fuel->id}", $trip->id], [($e = $this->hook('trip.expense')['data'])['deleted'], $e['rid'], $e['trip_id']]);
        $expense->delete();
        $this->assertSame([true, "exp:{$expense->id}"], [($h = $this->hook('trip.expense'))['data']['deleted'], $h['data']['rid']]);
        $this->fixture('trip.expense_deleted', $h);
    }

    public function test_fuel_without_a_trip_or_amount_is_silent(): void
    {
        FuelLog::create(['vehicle_id' => $this->vehicle->id, 'filled_at' => now(), 'liters' => 10, 'amount' => 12]);
        $trip = $this->dispatched([$this->shipment(25)]);
        $free = FuelLog::create(['vehicle_id' => $this->vehicle->id, 'filled_at' => now(), 'liters' => 10]);
        $this->assertSame($trip->id, $free->trip_id);
        $this->assertCount(0, $this->hooks('trip.expense'));
    }

    public function test_returned_to_the_pool_order_forgets_the_trip(): void
    {
        $id = $this->api('POST', '/api/v1/orders', $this->shipment(26))->json('data.id');
        $planning = app(PlanningService::class);
        $planning->createTrip(today(), $this->warehouse, $this->vehicle, $this->driver, [$id]);
        $order = Order::query()->with(['trip', 'tripStop'])->find($id);
        $planning->removeOrder($order);

        $data = $this->hook('order.status_changed', 'ship:26')['data'];
        $this->assertSame('new', $data['status']);
        $this->assertNull($data['delivery']['trip']);
        $this->assertNull($data['delivery']['tracking_url']);
    }

    public function test_receipt_completed(): void
    {
        $this->sendItems();
        $this->api('POST', '/api/v1/receipts', $this->receiptRequest())->assertCreated();
        $receiving = app(ReceivingService::class);
        $receipt = Receipt::query()->with('lines')->first();
        $receiving->receiveLine($receipt->lines[0], 95, 5);
        $receiving->receiveLine($receipt->lines[1], 20);
        $receiving->close($receipt->fresh());

        $hook = $this->hook('receipt.completed');
        $this->assertSame(['finax', 'ship:30'], [$hook['data']['source'], $hook['data']['external_id']]);
        $this->assertEquals(['n:501', 95, 5], [$hook['data']['lines'][0]['item_external_id'], $hook['data']['lines'][0]['received_qty'], $hook['data']['lines'][0]['damaged_qty']]);
        $this->fixture('receipt.completed', $hook);
    }

    private function receiptRequest(): array
    {
        return DataApiTest::receiptRequest();
    }

    public function test_existing_order_fields_are_unchanged(): void
    {
        $this->api('POST', '/api/v1/orders', $this->shipment(27))->assertCreated();
        $order = Order::query()->first();
        $payload = app(OrderService::class)->payload($order);
        $plain = (new \App\Http\Resources\OrderResource($order))->resolve();
        $this->assertSame(OrderStatus::New, $order->status);
        $this->assertSame(json_encode($plain), json_encode(array_diff_key($payload, ['delivery' => 1])));
        $this->assertArrayNotHasKey('delivery', $this->api('GET', '/api/v1/orders/external/ship:27')->json('data'));
    }
}
