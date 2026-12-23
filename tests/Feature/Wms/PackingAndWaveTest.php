<?php

namespace Tests\Feature\Wms;

use App\Enums\OrderStatus;
use App\Filament\App\Resources\Wms\PickLists\Pages\ViewPickList;
use App\Filament\App\Resources\Wms\Waves\Pages\ListWaves;
use App\Filament\App\Resources\Wms\Waves\Pages\ViewWave;
use App\Models\Customer;
use App\Models\Driver;
use App\Models\Item;
use App\Models\Order;
use App\Models\Tenant;
use App\Models\Trip;
use App\Models\Vehicle;
use App\Models\Warehouse;
use App\Models\Wms\Location;
use App\Models\Wms\Package;
use App\Models\Wms\PickList;
use App\Models\Wms\Wave;
use App\Services\Orders\OrderService;
use App\Services\Routing\PlanningService;
use App\Services\Wms\PackingService;
use App\Services\Wms\PickingService;
use App\Services\Wms\StockException;
use App\Services\Wms\StockService;
use App\Services\Wms\WaveService;
use App\Support\Barcode\Code128;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class PackingAndWaveTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $tenant;

    private Warehouse $wh;

    private Location $bin;

    private Item $water;

    private int $n = 0;

    protected function setUp(): void
    {
        parent::setUp();
        config(['integrations.routing.vroom_url' => null, 'integrations.routing.osrm_url' => null]);
        $this->tenant = $this->makeTenant()->refresh();
        $this->actAsTenant($this->tenant);
        $this->wh = Warehouse::create(['code' => 'W1', 'name' => 'Main', 'lat' => 40.38, 'lng' => 49.85]);
        $this->bin = Location::create(['warehouse_id' => $this->wh->id, 'code' => 'A-01', 'type' => 'pick', 'walk_sequence' => 1]);
        $this->water = Item::create(['sku' => 'WATER', 'name' => 'Su 0.5L', 'weight_kg' => 0.5]);
        Customer::create(['code' => 'C1', 'name' => 'Shop', 'lat' => 40.39, 'lng' => 49.86]);
    }

    private function trip(float $qty, ?string $start = null): Trip
    {
        $n = ++$this->n;
        $order = app(OrderService::class)->upsert(['customer_code' => 'C1', 'warehouse_code' => 'W1', 'lines' => [['sku' => 'WATER', 'quantity' => $qty]]], 'erp')[0];
        $trip = app(PlanningService::class)->createTrip(today(), $this->wh, Vehicle::create(['plate' => "10-PW-10{$n}", 'capacity_kg' => 1000]),
            Driver::create(['code' => "D{$n}", 'name' => 'Driver']), [$order->id]);
        if ($start) {
            $trip->forceFill(['planned_start_at' => today()->setTimeFromTimeString($start)])->save();
        }

        return $trip->fresh();
    }

    private function stock(float $qty): void
    {
        app(StockService::class)->receive($this->water, $this->bin, $qty, null);
    }

    private function pickEverything(PickList $list): void
    {
        foreach ($list->tasks()->get() as $task) {
            app(PickingService::class)->confirmPick($task, $task->quantity, null);
        }
    }

    private function assertRefused(string $code, callable $fn): void
    {
        try {
            $fn();
        } catch (StockException $e) {
            $this->assertSame($code, $e->errorCode);

            return;
        }
        $this->fail("expected {$code}");
    }

    public function test_sscc_numbers_are_valid_unique_and_use_the_company_prefix(): void
    {
        $this->assertSame(7, PackingService::checkDigit('10614141123456789'), 'the GS1 documentation example 106141411234567897');
        $order = $this->trip(5)->orders()->first();
        $packing = app(PackingService::class);

        $a = $packing->pack($order, 3);
        $this->assertSame([1, 2, 3], $a->pluck('no')->all());
        $this->assertCount(3, $a->pluck('sscc')->unique());
        $this->assertStringStartsWith('02000000', $a[0]->sscc);
        foreach (["]C100{$a[0]->sscc}", "(00){$a[0]->sscc}", "00{$a[0]->sscc}", $a[0]->sscc] as $scan) {
            $this->assertSame($a[0]->sscc, PackingService::normalizeScan($scan));
        }
        $this->assertNull(PackingService::normalizeScan(substr($a[0]->sscc, 0, 17).(((int) $a[0]->sscc[17] + 1) % 10)), 'a misread digit is refused');

        $this->tenant->forceFill(['settings' => array_replace_recursive($this->tenant->settings ?? [], ['wms' => ['gs1_prefix' => '476123456']])])->save();
        $this->actAsTenant($this->tenant->fresh());
        $b = app(PackingService::class)->pack($order, 1)->sole();
        $this->assertStringStartsWith('0476123456', $b->sscc);
        $this->assertSame(4, $b->no);
        $this->assertSame(4, $b->serial);
    }

    public function test_contents_never_exceed_what_was_picked(): void
    {
        $this->stock(8);
        $trip = $this->trip(10);
        $list = app(PickingService::class)->createForTrip($trip);
        foreach ($list->tasks()->where('status', 'open')->get() as $task) {
            app(PickingService::class)->confirmPick($task, $task->quantity, null);
        }
        $order = Order::sole();
        $line = $order->lines()->sole();
        $packing = app(PackingService::class);

        $box = $packing->pack($order, contents: [$line->id => 5])->sole();
        $this->assertEquals(5, $box->contents[0]['qty']);
        $this->assertEquals([$line->id => 3.0], $packing->remaining($order));
        $this->assertRefused('invalid_qty', fn () => $packing->pack($order, contents: [$line->id => 4]));
        $this->assertRefused('empty', fn () => $packing->pack($order, contents: [$line->id => 0]));
        $this->assertSame(1, Package::query()->count());
    }

    public function test_the_order_is_loaded_with_its_last_package(): void
    {
        $this->stock(100);
        $trip = $this->trip(10);
        $other = $this->trip(5);
        $picking = app(PickingService::class);
        $packing = app(PackingService::class);
        $list = $picking->createForTrip($trip);
        $otherList = $picking->createForTrip($other);
        [$p1, $p2] = $packing->pack($trip->orders()->first(), 2)->all();

        $this->assertRefused('not_picked', fn () => $packing->load($list, $p1));
        $this->pickEverything($list);
        $this->assertRefused('wrong_trip', fn () => $packing->load($otherList, $p1));

        $user = $this->makeUser($this->tenant, ['admin']);
        $url = "/api/mobile/v1/warehouse/pick-lists/{$list->id}/load";
        $h = ['Authorization' => 'Bearer '.$this->postJson('/api/mobile/v1/auth/login', ['email' => $user->email, 'password' => 'Secret-Pass-123', 'device_id' => 'scanner-1'])->assertOk()->json('token')];
        $this->getJson('/api/mobile/v1/warehouse/scan?code='.$p1->sscc, $h)->assertOk()->assertJsonPath('type', 'package')->assertJsonPath('data.no', 1);
        $this->postJson($url, ['code' => ']C100'.$p1->sscc], $h)->assertOk()->assertJsonPath('data.packages.loaded', 1)->assertJsonPath('data.packages.total', 2);
        $this->actAsTenant($this->tenant);
        $this->assertSame(OrderStatus::Picked, $trip->orders()->first()->status);
        $this->postJson($url, ['code' => $p1->sscc], $h)->assertOk()->assertJsonPath('data.packages.loaded', 1);
        $this->postJson($url, ['code' => $p2->sscc], $h)->assertOk()->assertJsonPath('data.order.status', 'loaded')->assertJsonPath('data.pick_list_status', 'loaded');
        $this->actAsTenant($this->tenant);
        $this->assertRefused('loaded', fn () => $packing->remove($p1->fresh()));
        $this->assertRefused('not_packable', fn () => $packing->pack($trip->orders()->first()));
    }

    public function test_labels_die_when_the_order_leaves_the_trip(): void
    {
        $this->stock(100);
        $trip = $this->trip(10);
        $list = app(PickingService::class)->createForTrip($trip);
        app(PackingService::class)->packAll($list);
        $this->assertGreaterThan(0, Package::query()->count());
        app(PickingService::class)->cancel($list);
        $this->assertSame(0, Package::query()->count());
    }

    public function test_labels_page_is_for_the_own_company_and_role_only(): void
    {
        $trip = $this->trip(5);
        $order = $trip->orders()->first();
        $package = app(PackingService::class)->pack($order, 2)->first();
        $url = route('packages.labels', ['order' => $order->id]);

        $this->get($url)->assertRedirect();
        $this->actingAs($this->makeUser($this->tenant))->get($url)->assertOk()->assertSee($package->sscc)->assertSee('1 / 2')->assertSee('<svg', false);
        $this->get(route('packages.labels'))->assertStatus(422);
        $foreign = $this->makeTenant();
        $this->actingAs($this->makeUser($foreign))->get($url)->assertNotFound();
        $this->actAsTenant($this->tenant);
        $this->actingAs($this->makeUser($this->tenant, ['driver']))->get($url)->assertForbidden();
    }

    public function test_code128_checksum_and_width(): void
    {
        $svg = Code128::sscc('106141411928374655');
        // start, FNC1, 10 pairs, checksum at 11 modules each, stop 13, quiet zones 20
        $this->assertStringContainsString('viewBox="0 0 '.(13 * 11 + 13 + 20).' 60"', $svg);
        $this->expectException(\InvalidArgumentException::class);
        Code128::sscc('123');
    }

    public function test_wave_gives_scarce_stock_to_the_trip_that_leaves_first(): void
    {
        $this->stock(100);
        $late = $this->trip(10, '14:00');
        $early = $this->trip(6, '08:00');
        $wave = app(WaveService::class)->create([$late->id, $early->id]);
        $row = app(WaveService::class)->view($wave)->sole();
        $this->assertEquals(16, $row['qty']);
        $this->assertCount(2, $row['split']);

        $this->assertRefused('invalid_qty', fn () => app(WaveService::class)->pick($wave, $row['key'], 17));
        app(WaveService::class)->pick($wave, $row['key'], 9);

        $picked = fn (Trip $t) => (float) $t->orders()->first()->lines()->sole()->picked_qty;
        $this->assertSame(6.0, $picked($early));
        $this->assertSame(3.0, $picked($late));
        $this->assertSame(['picked', 'picked'], $wave->pickLists()->pluck('status')->all());
        $this->assertFalse(app(WaveService::class)->view($wave)->sole()['open']);
    }

    public function test_wave_refuses_one_trip_and_lists_already_in_use(): void
    {
        $this->stock(100);
        [$a, $b, $c] = [$this->trip(1), $this->trip(1), $this->trip(1)];
        $waves = app(WaveService::class);
        $this->assertRefused('too_few', fn () => $waves->create([$a->id]));
        $waves->create([$a->id, $b->id]);
        $this->assertRefused('busy', fn () => $waves->create([$b->id, $c->id]));
        $this->assertSame(2, PickList::query()->count(), 'the refused wave leaves no pick list behind');
    }

    public function test_panel_pages(): void
    {
        $this->stock(100);
        [$a, $b] = [$this->trip(4), $this->trip(3)];
        $this->actingAs($this->makeUser($this->tenant));
        Filament::setCurrentPanel(Filament::getPanel('app'));

        Livewire::test(ListWaves::class)->callAction('createWave', ['trips' => [$a->id, $b->id]])->assertHasNoActionErrors();
        $wave = Wave::sole();
        Livewire::test(ListWaves::class)->assertCanSeeTableRecords([$wave])->assertSee($a->number);
        $key = app(WaveService::class)->view($wave)->sole()['key'];
        Livewire::test(ViewWave::class, ['record' => $wave->id])->assertOk()->assertSee('A-01')
            ->callAction('pickGroup', ['qty' => 7], ['key' => $key])->assertHasNoActionErrors()
            ->callAction('labels');
        $this->assertSame(['picked', 'picked'], $wave->pickLists()->pluck('status')->all());

        $order = $a->orders()->with('lines')->first();
        Package::query()->delete();
        $page = Livewire::test(ViewPickList::class, ['record' => PickList::query()->where('trip_id', $a->id)->sole()->id])->assertOk();
        $page->callAction('packOrder', ['mode' => 'count', 'type' => 'pallet', 'count' => 2, 'weight_kg' => 12.5], ['order' => $order->id])->assertHasNoActionErrors();
        $this->assertSame(['pallet', 'pallet'], Package::query()->pluck('type')->all());
        $page->callAction('clearPackages', arguments: ['order' => $order->id]);
        $this->assertSame(0, Package::query()->count());
        $page->callAction('packOrder', ['mode' => 'contents', 'type' => 'box', 'lines' => [['id' => $order->lines[0]->id, 'qty' => 4]]], ['order' => $order->id])->assertHasNoActionErrors();
        $this->assertEquals(4, Package::sole()->contents[0]['qty']);
    }
}
