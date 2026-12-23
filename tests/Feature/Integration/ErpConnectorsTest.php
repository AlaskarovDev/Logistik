<?php

namespace Tests\Feature\Integration;

use App\Enums\OrderStatus;
use App\Filament\App\Resources\ErpConnections\ErpConnectionResource;
use App\Integrations\ErpSyncService;
use App\Integrations\Logo\LogoConnector;
use App\Integrations\OneC\OneCConnector;
use App\Models\Customer;
use App\Models\ErpConnection;
use App\Models\IntegrationLog;
use App\Models\Item;
use App\Models\Order;
use App\Models\Tenant;
use App\Models\Warehouse;
use App\Services\Orders\OrderService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use PDO;
use Tests\TestCase;

class ErpConnectorsTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $tenant;

    protected function setUp(): void
    {
        parent::setUp();
        $this->tenant = $this->makeTenant();
        $this->actAsTenant($this->tenant);
        Warehouse::create(['code' => 'MAIN', 'name' => 'Main']);
    }

    /** A fake "Logo" database (SQLite) with the tables our test queries read. */
    private function logoPdo(): PDO
    {
        $pdo = new PDO('sqlite::memory:');
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $pdo->exec('CREATE TABLE LG_015_CLCARD (LOGICALREF INT, CODE TEXT, DEFINITION_ TEXT, LATITUTE REAL, LONGITUDE REAL, MODIFIED TEXT)');
        $pdo->exec("INSERT INTO LG_015_CLCARD VALUES (11, ' 120.01 ', 'Bravo #1 ', 40.41, 49.86, '2026-10-20 10:00:00'), (12, '120.02', 'Araz #7', NULL, NULL, '2026-10-21 09:00:00')");
        $pdo->exec('CREATE TABLE LG_015_ITEMS (LOGICALREF INT, CODE TEXT, NAME TEXT, UNIT TEXT, W REAL, MODIFIED TEXT)');
        $pdo->exec("INSERT INTO LG_015_ITEMS VALUES (501, 'SU05', 'Su 0.5L', 'ƏDƏD', 0.52, '2026-10-20 00:00:00')");
        $pdo->exec('CREATE TABLE LG_015_ITMUNITA (ITEMREF INT, UNIT TEXT, CONVFACT1 REAL, CONVFACT2 REAL)');
        $pdo->exec("INSERT INTO LG_015_ITMUNITA VALUES (501, 'QUTU', 1, 12)");
        $pdo->exec('CREATE TABLE LG_015_01_ORFICHE (LOGICALREF INT, FICHENO TEXT, DATE_ TEXT, CLIENTREF INT, SOURCEINDEX INT, STATUS INT, MODIFIED TEXT)');
        $pdo->exec("INSERT INTO LG_015_01_ORFICHE VALUES (9001, 'SS-0001', '2026-10-21 00:00:00', 11, 0, 4, '2026-10-21 12:00:00'), (9002, 'SS-0002', '2026-10-21 00:00:00', 12, 0, 1, '2026-10-21 12:30:00')");
        $pdo->exec('CREATE TABLE LG_015_01_ORFLINE (LOGICALREF INT, ORDFICHEREF INT, LINENO_ INT, STOCKREF INT, UNIT TEXT, AMOUNT REAL, PRICE REAL)');
        $pdo->exec("INSERT INTO LG_015_01_ORFLINE VALUES (1, 9001, 1, 501, 'QUTU', 2, 5.4), (2, 9001, 2, 501, 'ƏDƏD', 6, 0.45)");

        return $pdo;
    }

    private function logoConnection(array $settings = []): ErpConnection
    {
        return ErpConnection::create([
            'name' => 'Logo test', 'driver' => 'logo_sql', 'source' => 'logo',
            'settings' => array_replace_recursive([
                'host' => 'erp.example.com', 'database' => 'LOGO', 'username' => 'u', 'password' => 'S3cr3t-Logo-Pw', 'firm' => 15, 'period' => 1,
                'warehouse_map' => ['0' => 'MAIN'],
                'queries' => [
                    'customers' => 'SELECT LOGICALREF AS external_id, CODE AS code, DEFINITION_ AS name, LATITUTE AS lat, LONGITUDE AS lng, MODIFIED AS _cursor FROM LG_{FIRM}_CLCARD WHERE MODIFIED >= :since ORDER BY MODIFIED',
                    'items' => 'SELECT LOGICALREF AS external_id, CODE AS sku, NAME AS name, UNIT AS unit, W AS weight_kg, MODIFIED AS _cursor FROM LG_{FIRM}_ITEMS WHERE MODIFIED >= :since',
                    'item_units' => 'SELECT ITEMREF AS item_external_id, UNIT AS unit, CONVFACT2 / CONVFACT1 AS factor FROM LG_{FIRM}_ITMUNITA',
                    'orders' => 'SELECT O.LOGICALREF AS external_id, O.FICHENO AS number, O.DATE_ AS order_date, C.CODE AS customer_code, O.SOURCEINDEX AS warehouse_nr, L.LOGICALREF AS line_external_id, L.LINENO_ AS line_no, I.CODE AS sku, L.UNIT AS unit, L.AMOUNT AS quantity, L.PRICE AS unit_price, O.MODIFIED AS _cursor FROM LG_{FIRM}_{PERIOD}_ORFICHE O JOIN LG_{FIRM}_{PERIOD}_ORFLINE L ON L.ORDFICHEREF = O.LOGICALREF JOIN LG_{FIRM}_CLCARD C ON C.LOGICALREF = O.CLIENTREF JOIN LG_{FIRM}_ITEMS I ON I.LOGICALREF = L.STOCKREF WHERE O.STATUS = 4 AND O.MODIFIED >= :since ORDER BY O.LOGICALREF, L.LINENO_',
                ],
            ], $settings),
        ]);
    }

    public function test_logo_sync_maps_customers_items_units_and_orders(): void
    {
        $connection = $this->logoConnection();
        $pdo = $this->logoPdo();
        $connector = new LogoConnector($connection, fn () => $pdo);

        $summary = app(ErpSyncService::class)->sync($connection, $connector);

        $this->assertSame(2, $summary['customers']['created']);
        $this->assertSame(1, $summary['orders']['created']);
        $this->assertSame('Bravo #1', Customer::query()->where('code', '120.01')->value('name'), 'trimmed');

        $item = Item::query()->with('units')->sole();
        $this->assertSame('logo', $item->source);
        $this->assertEquals(12.0, $item->units->firstWhere('unit', 'QUTU')->factor);

        $order = Order::with('lines')->sole();
        $this->assertSame(['logo', '9001', 'SS-0001'], [$order->source, $order->external_id, $order->number]);
        $this->assertSame('MAIN', $order->warehouse->code);
        $this->assertEquals(12.0, $order->lines[0]->unit_factor, 'QUTU → 12 base units');
        $this->assertEqualsWithDelta(2 * 12 * 0.52 + 6 * 0.52, $order->total_weight_kg, 0.001);
        $this->assertSame('2026-10-21 12:00:00', $connection->fresh()->cursor('orders'));
        $this->assertSame('ok', $connection->fresh()->last_status);

        // Second run only reads changes after the cursor: nothing new.
        $again = app(ErpSyncService::class)->sync($connection->fresh(), new LogoConnector($connection->fresh(), fn () => $pdo));
        $this->assertSame(0, $again['orders']['created']);
    }

    public function test_logo_sync_does_not_overwrite_orders_in_progress(): void
    {
        $connection = $this->logoConnection();
        $pdo = $this->logoPdo();
        app(ErpSyncService::class)->sync($connection, new LogoConnector($connection, fn () => $pdo));
        app(OrderService::class)->transition(Order::sole(), OrderStatus::Planned);

        $connection->forceFill(['cursors' => null])->save();
        $summary = app(ErpSyncService::class)->sync($connection->fresh(), new LogoConnector($connection->fresh(), fn () => $pdo));

        $this->assertSame(1, $summary['orders']['skipped']);
        $this->assertSame(OrderStatus::Planned, Order::sole()->status);
    }

    public function test_logo_read_queries_must_be_single_selects(): void
    {
        $connection = $this->logoConnection(['queries' => ['customers' => 'DELETE FROM LG_{FIRM}_CLCARD']]);
        $pdo = $this->logoPdo();

        app(ErpSyncService::class)->sync($connection, new LogoConnector($connection, fn () => $pdo));

        $this->assertSame('error', $connection->fresh()->last_status);
        $this->assertSame(2, (int) $pdo->query('SELECT COUNT(*) FROM LG_015_CLCARD')->fetchColumn(), 'nothing deleted');
        $this->assertTrue(IntegrationLog::query()->where('status', 'error')->exists());
    }

    public function test_logo_writes_back_final_results(): void
    {
        $pdo = $this->logoPdo();
        $pdo->exec('ALTER TABLE LG_015_01_ORFICHE ADD COLUMN GENEXP4 TEXT');
        $connection = $this->logoConnection(['writeback_sql' => 'UPDATE LG_{FIRM}_{PERIOD}_ORFICHE SET GENEXP4 = :status WHERE LOGICALREF = :external_id']);
        $connection->update(['push_results' => true]);
        app(ErpSyncService::class)->sync($connection, new LogoConnector($connection, fn () => $pdo));

        app(OrderService::class)->transition(Order::sole(), OrderStatus::Cancelled);
        $summary = app(ErpSyncService::class)->sync($connection->fresh(), new LogoConnector($connection->fresh(), fn () => $pdo));

        $this->assertSame(1, $summary['results']['updated']);
        $this->assertSame('cancelled', $pdo->query('SELECT GENEXP4 FROM LG_015_01_ORFICHE WHERE LOGICALREF = 9001')->fetchColumn());
        $this->assertNotNull(Order::sole()->erp_synced_at);
    }

    public function test_internal_hosts_are_rejected_for_mssql(): void
    {
        $connection = $this->logoConnection(['host' => '10.0.0.5']);
        $this->expectException(\InvalidArgumentException::class);
        (new LogoConnector($connection))->test();
    }

    public function test_one_c_odata_sync_with_paging_and_item_refs(): void
    {
        config(['integrations.allow_private_webhooks' => true]); // no DNS in tests
        Http::fake(function ($request) {
            $url = urldecode($request->url());

            return match (true) {
                str_contains($url, 'Catalog_Контрагенты') => Http::response(['value' => [
                    ['Ref_Key' => 'c-guid-1', 'Code' => '000001', 'Description' => 'Bazarstore #3', 'ИНН' => '1500000001'],
                ]]),
                str_contains($url, 'Catalog_Номенклатура') => Http::response(['value' => [
                    ['Ref_Key' => 'i-guid-1', 'Code' => 'TEA-100', 'Description' => 'Çay 100q'],
                ]]),
                str_contains($url, 'Document_ЗаказКлиента') => Http::response(['value' => [[
                    'Ref_Key' => 'o-guid-1', 'Number' => 'ЗК-0042', 'Date' => '2026-10-21T09:15:00', 'ДатаОтгрузки' => '2026-10-22T00:00:00',
                    'Контрагент_Key' => 'c-guid-1', 'Склад_Key' => 's-guid', 'Комментарий' => '',
                    'Товары' => [['LineNumber' => 1, 'Номенклатура_Key' => 'i-guid-1', 'Количество' => 10, 'Цена' => 3.2, 'Сумма' => 32]],
                ]]]),
                default => Http::response(['value' => []]),
            };
        });

        $connection = ErpConnection::create([
            'name' => '1C UT', 'driver' => 'onec_odata', 'source' => '1c',
            'settings' => ['base_url' => 'https://1c.example.com/ut/odata/standard.odata', 'username' => 'odata', 'password' => 'x', 'warehouse_map' => ['s-guid' => 'MAIN']],
        ]);

        $summary = app(ErpSyncService::class)->sync($connection, new OneCConnector($connection));

        $this->assertSame(1, $summary['orders']['created'], json_encode($summary));
        $order = Order::with(['lines', 'customer'])->sole();
        $this->assertSame(['1c', 'o-guid-1', 'ЗК-0042'], [$order->source, $order->external_id, $order->number]);
        $this->assertSame('Bazarstore #3', $order->customer->name);
        $this->assertSame('2026-10-22', $order->delivery_date->toDateString());
        $this->assertSame('TEA-100', $order->lines[0]->sku, 'item resolved by its 1C Ref_Key');
        $this->assertSame('MAIN', $order->warehouse->code);
        Http::assertSent(fn ($request) => $request->hasHeader('Authorization') && str_contains(urldecode($request->url()), "Date ge datetime'"));
    }

    public function test_one_c_orders_corrected_later_are_read_again_and_unchanged_ones_skipped(): void
    {
        config(['integrations.allow_private_webhooks' => true]);
        $qty = 10;
        $filters = [];
        Http::fake(function ($request) use (&$qty, &$filters) {
            $url = urldecode($request->url());
            if (! str_contains($url, 'Document_ЗаказКлиента')) {
                return Http::response(['value' => str_contains($url, 'Контрагенты') ? [['Ref_Key' => 'c1', 'Code' => '1', 'Description' => 'Shop']] : []]);
            }
            $filters[] = $url;

            return Http::response(['value' => [[
                'Ref_Key' => 'o1', 'Number' => 'ZK-1', 'Date' => '2026-10-21T09:15:00', 'Контрагент_Key' => 'c1',
                'Товары' => [['LineNumber' => 1, 'Номенклатура_Key' => 'i1', 'Количество' => $qty, 'Цена' => 1, 'Сумма' => $qty]],
            ]]]);
        });
        $connection = ErpConnection::create(['name' => '1C', 'driver' => 'onec_odata', 'source' => '1c',
            'settings' => ['base_url' => 'https://1c.example.com/odata', 'username' => 'u', 'password' => 'x']]);
        $sync = fn () => app(ErpSyncService::class)->sync($connection->fresh(), new OneCConnector($connection->fresh()))['orders'];
        \App\Models\Item::create(['sku' => 'TEA', 'name' => 'Tea', 'source' => '1c', 'external_id' => 'i1']);

        $this->assertSame(1, $sync()['created']);
        $this->assertSame(['created' => 0, 'updated' => 0, 'skipped' => 1, 'failed' => 0], $sync());
        $this->assertStringContainsString("Date ge datetime'2026-10-14", end($filters), 'a week before the newest document');

        $qty = 7;
        $this->assertSame(1, $sync()['updated']);
        $this->assertEquals(7, Order::sole()->total_qty);
    }

    public function test_connection_screen_hides_password_and_keeps_it_on_edit(): void
    {
        $admin = $this->makeUser($this->tenant);
        $connection = $this->logoConnection();
        $this->actingAs($admin);

        $this->get(ErpConnectionResource::getUrl('index', panel: 'app'))->assertOk()->assertSee('Logo test');
        $this->get(ErpConnectionResource::getUrl('edit', ['record' => $connection], panel: 'app'))->assertOk()->assertDontSee('S3cr3t-Logo-Pw');

        $merged = ErpConnectionResource::mergeSettings(['settings' => ['host' => 'new.example.com']], $connection);
        $this->assertSame('S3cr3t-Logo-Pw', $merged['settings']['password']);
        $this->assertSame('new.example.com', $merged['settings']['host']);
    }
}
