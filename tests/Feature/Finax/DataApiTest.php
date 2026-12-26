<?php

namespace Tests\Feature\Finax;

use App\Enums\OrderStatus;
use App\Models\Customer;
use App\Models\Driver;
use App\Models\DriverAbsence;
use App\Models\Item;
use App\Models\Order;
use App\Models\Trip;
use App\Models\Vehicle;
use App\Models\Wms\Receipt;
use App\Models\Zone;
use App\Services\Routing\PlanningService;
use App\Support\Modules;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class DataApiTest extends TestCase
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

    public static function receiptRequest(): array
    {
        return [
            'external_id' => 'ship:30',
            'warehouse_code' => 'W1',
            'supplier_name' => 'Nümunə Təchizatçı MMC',
            'supplier_document' => 'LG00030',
            'expected_at' => today()->toDateString(),
            'notes' => null,
            'lines' => [
                ['item_external_id' => 'n:501', 'sku' => 'SU-05', 'quantity' => 100, 'unit' => 'ədəd'],
                ['item_external_id' => 'n:502', 'sku' => 'N502', 'quantity' => 20, 'unit' => 'ədəd'],
            ],
        ];
    }

    public function test_shipments_of_every_kind_are_accepted(): void
    {
        $this->sendItems()->assertOk()->assertJsonPath('summary.created', 2);
        $this->fixture('request_items.batch', $this->itemsRequest());

        $order = $this->shipment(12);
        $response = $this->api('POST', '/api/v1/orders', $order)->assertCreated()
            ->assertJsonPath('data.source', 'finax')->assertJsonPath('data.customer.external_id', 'p:31')->assertJsonPath('data.cod_amount', 118);
        $this->fixture('request_order', $order);
        $this->fixture('response_order', $response->json());
        $this->assertSame(Item::query()->where('external_id', 'n:501')->value('id'), Order::query()->first()->lines[0]->item_id);

        // Retail sale: no contractor, no coordinates, paid already.
        $pos = $this->shipment(13, [
            'customer' => ['code' => 'FXS13', 'external_id' => 's:13', 'name' => 'Pərakəndə alıcı', 'phone' => '+994500000001', 'address' => 'Bakı, Nümunə küç. 2'],
            'payment_method' => 'credit', 'cod_amount' => 0, 'ship_to_name' => 'Pərakəndə alıcı', 'ship_to_address' => 'Bakı, Nümunə küç. 2', 'ship_to_phone' => '+994500000001',
        ]);
        $this->api('POST', '/api/v1/orders', $pos)->assertCreated()->assertJsonPath('data.cod_amount', 0)->assertJsonPath('data.payment_method', 'credit');
        $this->fixture('request_order_pos', $pos);

        $return = $this->shipment(14, ['type' => 'return', 'payment_method' => 'credit', 'cod_amount' => 0]);
        $this->api('POST', '/api/v1/orders', $return)->assertCreated()->assertJsonPath('data.type', 'return')->assertJsonPath('data.cod_amount', 0);
        $this->fixture('request_return', $return);

        foreach (['card', 'transfer'] as $i => $method) {
            $this->api('POST', '/api/v1/orders', $this->shipment(15 + $i, ['payment_method' => $method, 'cod_amount' => 50]))->assertCreated()
                ->assertJsonPath('data.payment_method', $method)->assertJsonPath('data.cod_amount', 50);
        }
        $this->api('POST', '/api/v1/orders', $this->shipment(19, ['payment_method' => 'none']))->assertStatus(422);

        // Same shipment again: replaced, not doubled.
        $this->api('POST', '/api/v1/orders', $order)->assertOk();
        $this->assertSame(5, Order::query()->count());
    }

    public function test_empty_values_and_numeric_line_ids_are_tolerated(): void
    {
        $order = $this->shipment(17, ['cod_amount' => null, 'payment_method' => null, 'currency' => null, 'priority' => null, 'type' => null,
            'customer' => ['code' => 'FX40', 'external_id' => 'p:40', 'name' => 'Yeni', 'phone' => null, 'address' => null, 'lat' => null, 'lng' => null]]);
        $order['lines'][0]['external_line_id'] = 171;
        $this->api('POST', '/api/v1/orders', $order)->assertCreated()->assertJsonPath('data.payment_method', 'credit')
            ->assertJsonPath('data.cod_amount', 0)->assertJsonPath('data.lines.0.external_line_id', '171');

        // The point set on the map in Logistic survives the next shipment.
        Customer::query()->where('code', 'FX40')->first()->update(['lat' => 40.5, 'lng' => 49.9]);
        $this->api('POST', '/api/v1/orders', ['external_id' => 'ship:18', 'number' => 'LG00018'] + $order)->assertCreated();
        $this->assertSame(40.5, Customer::query()->where('code', 'FX40')->first()->lat);

        $order['lines'][0]['external_line_id'] = ['x'];
        $this->api('POST', '/api/v1/orders', $order)->assertStatus(422);
    }

    public function test_receipts_are_accepted_and_cancelled(): void
    {
        $this->sendItems();
        $request = self::receiptRequest();
        $this->api('POST', '/api/v1/receipts', $request)->assertCreated()->assertJsonPath('data.status', 'expected');
        $this->fixture('request_receipt', $request);

        unset($request['lines'][0]['sku']);
        $this->api('POST', '/api/v1/receipts', $request)->assertOk();
        $this->assertSame(2, Receipt::query()->first()->lines()->count());
        $request['lines'][0]['item_external_id'] = 'n:999';
        $this->api('POST', '/api/v1/receipts', $request)->assertStatus(422);

        $cancel = ['external_id' => 'ship:30', 'kind' => 'receipt'];
        Receipt::query()->first()->forceFill(['status' => 'receiving'])->save();
        $this->api('POST', '/api/finax/cancel', $cancel)->assertStatus(409)->assertJsonPath('error.code', 'in_progress');
        Receipt::query()->first()->forceFill(['status' => 'expected'])->save();
        $this->api('POST', '/api/finax/cancel', $cancel)->assertOk();
        $this->api('POST', '/api/finax/cancel', $cancel)->assertOk();
        $this->assertSame('cancelled', Receipt::query()->first()->status);

        $this->tenant->update(['modules' => array_values(array_diff(Modules::sellable(), [Modules::WMS]))]);
        $this->api('POST', '/api/v1/receipts', self::receiptRequest())->assertForbidden()->assertJsonPath('error.code', 'module_disabled');
    }

    public function test_cancelling_a_shipment(): void
    {
        $this->api('POST', '/api/finax/cancel', ['external_id' => 'ship:1', 'kind' => 'order'])->assertNotFound()->assertJsonPath('error.code', 'not_found');

        $ids = [];
        foreach ([1, 2] as $n) {
            $ids[] = $this->api('POST', '/api/v1/orders', $this->shipment($n, ['customer' => ['code' => "FX{$n}", 'name' => "M{$n}", 'lat' => 40.4 + $n / 100, 'lng' => 49.86]]))->json('data.id');
        }
        $planning = app(PlanningService::class);
        $trip = $planning->createTrip(today(), $this->warehouse, $this->vehicle, $this->driver, $ids);
        $planning->markReady($trip);

        $this->api('POST', '/api/finax/cancel', ['external_id' => 'ship:1', 'kind' => 'order', 'note' => 'x'])->assertOk()->assertJsonPath('data.status', 'cancelled');
        $this->api('POST', '/api/finax/cancel', ['external_id' => 'ship:1', 'kind' => 'order'])->assertOk();
        $this->assertSame(OrderStatus::Cancelled, Order::query()->find($ids[0])->status);
        $this->assertSame([1, 1], [$trip->stops()->count(), $trip->fresh()->orders_count], 'the stop is gone from the trip');

        $planning->start($trip->fresh());
        $this->api('POST', '/api/finax/cancel', ['external_id' => 'ship:2', 'kind' => 'order'])->assertStatus(409)->assertJsonPath('error.code', 'in_progress');
        $this->deliver($trip, ['ship:2' => ['outcome' => 'failed', 'reason_code' => 'CLOSED']]);
        $this->api('POST', '/api/finax/cancel', ['external_id' => 'ship:2', 'kind' => 'order'])->assertStatus(409); // still on the vehicle
        $planning->complete($trip->fresh());
        $this->api('POST', '/api/finax/cancel', ['external_id' => 'ship:2', 'kind' => 'order'])->assertOk();
    }

    public function test_picked_shipment_gives_its_stock_back_when_cancelled(): void
    {
        $id = $this->api('POST', '/api/v1/orders', $this->shipment(3))->json('data.id');
        app(PlanningService::class)->createTrip(today(), $this->warehouse, $this->vehicle, $this->driver, [$id]);
        app(\App\Services\Orders\OrderService::class)->transition(Order::query()->find($id), OrderStatus::Picking);
        app(\App\Services\Orders\OrderService::class)->transition(Order::query()->find($id), OrderStatus::Picked);
        $this->api('POST', '/api/finax/cancel', ['external_id' => 'ship:3', 'kind' => 'order'])->assertOk();
        $this->assertSame(OrderStatus::Cancelled, Order::query()->find($id)->status);
    }

    public function test_drivers_are_synced(): void
    {
        $request = ['drivers' => [
            ['hr_id' => 7, 'code' => 'HR7', 'name' => 'Sürücü Bir', 'phone' => '+994500000007', 'active' => true],
            ['hr_id' => 8, 'code' => 'HR8', 'name' => 'Sürücü İki', 'phone' => null, 'active' => true],
            ['hr_id' => 9, 'code' => 'HR9', 'name' => 'Çıxmış', 'phone' => null, 'active' => false],
        ]];
        $response = $this->api('POST', '/api/finax/drivers', $request)->assertOk()
            ->assertJsonPath('data.0.driver_id', $this->driver->id)->assertJsonPath('data.2.driver_id', null);
        $this->fixture('request_drivers', $request);
        $this->fixture('drivers', $response->json());
        $this->assertSame(['finax', 'h:7', 'Sürücü Bir'], array_values($this->driver->fresh()->only(['source', 'external_id', 'name'])));

        $this->api('POST', '/api/finax/drivers', ['drivers' => [['hr_id' => 7, 'code' => 'HR7', 'name' => 'Sürücü Bir', 'phone' => null, 'active' => false]]])->assertOk();
        $this->assertFalse($this->driver->fresh()->is_active);
        $this->assertSame('+994500000007', $this->driver->fresh()->phone);

        // Licence limit: told per driver, the others are saved.
        $this->tenant->update(['max_drivers' => 1]);
        $this->api('POST', '/api/finax/drivers', ['drivers' => [['hr_id' => 7, 'code' => 'HR7', 'name' => 'Sürücü Bir', 'active' => true], ['hr_id' => 8, 'code' => 'HR8', 'name' => 'Yeni ad', 'active' => true]]])
            ->assertOk()->assertJsonPath('data.0.driver_id', null)->assertJsonPath('data.1.code', 'HR8');
        $this->assertSame('Yeni ad', Driver::query()->where('code', 'HR8')->value('name'));
        $this->api('POST', '/api/finax/drivers', ['drivers' => [['hr_id' => 99, 'code' => 'HR8', 'name' => 'Başqası', 'active' => true]]])
            ->assertOk()->assertJsonPath('data.0.driver_id', null);
        $this->assertSame('h:8', Driver::query()->where('code', 'HR8')->value('external_id'));
    }

    public function test_absent_driver_is_not_suggested_but_can_be_chosen_with_a_warning(): void
    {
        $this->api('POST', '/api/finax/absences', ['hr_id' => 7, 'days' => []])->assertNotFound()->assertJsonPath('error.code', 'driver_not_found');
        $this->driver->update(['source' => 'finax', 'external_id' => 'h:7']);
        DriverAbsence::create(['driver_id' => $this->driver->id, 'date_from' => '2020-01-01', 'date_to' => '2020-01-02']); // entered here by hand

        $request = ['hr_id' => 7, 'days' => [['from' => today()->toDateString(), 'to' => today()->addDays(2)->toDateString(), 'label' => 'Məzuniyyət']]];
        $this->fixture('request_absences', $request);
        $this->api('POST', '/api/finax/absences', $request)->assertOk()->assertJsonPath('data.count', 1);
        $this->api('POST', '/api/finax/absences', $request)->assertOk();
        $this->assertSame(2, $this->driver->absences()->count(), 'replaced, the manual one is kept');
        foreach ([-1 => true, 0 => false, 2 => false, 3 => true] as $offset => $free) {
            $this->assertSame($free, Driver::query()->availableOn(today()->addDays($offset))->exists(), "day {$offset}");
        }

        $planning = app(PlanningService::class);
        $order = fn (int $n) => $this->api('POST', '/api/v1/orders', $this->shipment($n))->json('data.id');
        $auto = $planning->autoPlan(today(), $this->warehouse, [$this->vehicle->id], [$order(1)]);
        $this->assertNull($auto['trips'][0]->driver_id);
        $later = $planning->autoPlan(today()->addDays(3), $this->warehouse, [$this->vehicle->id], [$order(2)]);
        $this->assertSame($this->driver->id, $later['trips'][0]->driver_id);

        $zone = Zone::create(['code' => 'Z', 'name' => 'Z']);
        $zone->vehicles()->attach($this->vehicle->id);
        $zone->drivers()->attach($this->driver->id);
        Order::query()->whereKey($id = $order(3))->update(['zone_id' => $zone->id]);
        $this->assertNull($planning->autoPlanByZones(today(), $this->warehouse, [$id])['trips'][0]->driver_id);

        $manual = $planning->createTrip(today(), $this->warehouse, Vehicle::create(['plate' => '77-ZZ-777', 'capacity_kg' => 5000]), $this->driver->fresh(), [$order(4)]);
        $this->assertStringContainsString('Məzuniyyət', implode(' ', $planning->readinessWarnings($manual)));
        $groups = Driver::optionsFor(today());
        $this->assertCount(1, $groups);
        $this->assertStringContainsString('Məzuniyyət', array_values(array_values($groups)[0])[0]);

        $this->api('POST', '/api/finax/absences', ['hr_id' => 7, 'days' => [['from' => '2027-02-10', 'to' => '2027-02-01']]])->assertStatus(422);
        $this->api('POST', '/api/finax/absences', ['hr_id' => 7, 'days' => []])->assertOk();
        $this->assertTrue(Driver::query()->availableOn(today())->exists());
    }

    public function test_overview_trips_and_proof_files(): void
    {
        $this->travelTo(today('Asia/Baku')->setTime(7, 0)); // before the planned start, or the trip is rightly late
        $trip = $this->dispatched([$this->shipment(12), $this->shipment(13, ['customer' => ['code' => 'FX32', 'name' => 'B', 'lat' => 40.41, 'lng' => 49.86]])]);
        $pod = $this->deliver($trip, ['ship:12' => ['outcome' => 'delivered']], ['amount' => 118, 'method' => 'cash']);

        $overview = $this->api('GET', '/api/finax/overview')->assertOk()
            ->assertJsonPath('data.today', ['trips' => 1, 'active' => 1, 'delivered' => 1, 'failed' => 0, 'late' => 0])
            ->assertJsonPath('data.cod_open', 118)
            ->assertJsonPath('data.drivers_on_road.0', ['code' => 'HR7', 'name' => 'Sürücü Nümunə', 'plate' => '10-AB-123', 'trip_no' => $trip->number, 'done' => 1, 'total' => 2]);
        $this->fixture('overview', $overview->json());

        $this->deliver($trip, ['ship:13' => ['outcome' => 'failed', 'reason_code' => 'CLOSED']]);
        $this->api('GET', '/api/finax/overview')->assertJsonPath('data.today.failed', 1);
        app(PlanningService::class)->complete($trip->fresh());

        $day = today()->toDateString();
        $trips = $this->api('GET', "/api/finax/trips?from={$day}&to={$day}")->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $trip->id);
        $this->fixture('trips', $trips->json());
        $hook = $this->hook('trip.completed')['data'];
        $strip = fn (array $t) => ['expenses' => array_map(fn ($e) => array_diff_key($e, ['at_ms' => 1]), $t['expenses'])] + $t;
        $this->assertEquals($strip($hook), $strip($trips->json('data.0')), 'same shape as the webhook');
        $this->api('GET', '/api/finax/trips?from=2026-01-01&to=2026-12-31')->assertStatus(422);

        $file = $this->api('GET', "/api/finax/pod/{$pod->id}/photo/0")->assertOk();
        $this->assertSame(\Illuminate\Support\Facades\Storage::disk('local')->get($pod->photo_paths[0]), $file->streamedContent());
        $this->api('GET', "/api/finax/pod/{$pod->id}/signature")->assertOk();
        $this->api('GET', "/api/finax/pod/{$pod->id}/photo/5")->assertNotFound();
        Order::query()->update(['source' => 'erp']);
        $this->api('GET', "/api/finax/pod/{$pod->id}/signature")->assertNotFound();
    }

    public function test_other_tenants_and_scopes_are_kept_out(): void
    {
        $trip = $this->dispatched([$this->shipment(12)]);
        $pod = $this->deliver($trip, ['ship:12' => ['outcome' => 'delivered']]);
        $this->driver->update(['source' => 'finax', 'external_id' => 'h:7']);

        $foreign = $this->finaxKey($this->makeTenant());
        $day = today()->toDateString();
        $this->api('GET', "/api/finax/pod/{$pod->id}/signature", key: $foreign)->assertNotFound();
        $this->api('GET', "/api/finax/trips?from={$day}&to={$day}", key: $foreign)->assertOk()->assertJsonCount(0, 'data');
        $this->api('GET', '/api/finax/overview', key: $foreign)->assertOk()->assertJsonPath('data.today.trips', 0);
        $this->api('POST', '/api/finax/cancel', ['external_id' => 'ship:12', 'kind' => 'order'], $foreign)->assertNotFound();
        $this->api('POST', '/api/finax/absences', ['hr_id' => 7, 'days' => []], $foreign)->assertNotFound();

        $weak = $this->finaxKey($this->tenant, ['master:read']);
        foreach ([['POST', 'cancel'], ['POST', 'drivers'], ['POST', 'absences'], ['GET', 'overview'], ['GET', 'trips'], ['GET', "pod/{$pod->id}/signature"]] as [$method, $path]) {
            $this->api($method, "/api/finax/{$path}", key: $weak)->assertForbidden()->assertJsonPath('error.code', 'insufficient_scope');
        }
    }

    public function test_writes_are_idempotent(): void
    {
        $body = ['drivers' => [['hr_id' => 50, 'code' => 'HR50', 'name' => 'A', 'active' => true]]];
        $headers = ['Authorization' => "Bearer {$this->key}", 'Idempotency-Key' => 'drv-1'];
        $this->postJson('/api/finax/drivers', $body, $headers)->assertOk();
        $this->postJson('/api/finax/drivers', $body, $headers)->assertOk()->assertHeader('Idempotent-Replayed', 'true');
        $body['drivers'][0]['name'] = 'B';
        $this->postJson('/api/finax/drivers', $body, $headers)->assertStatus(422)->assertJsonPath('error.code', 'idempotency_key_reused');
    }
}
