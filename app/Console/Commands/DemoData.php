<?php

namespace App\Console\Commands;

use App\Models\Customer;
use App\Models\Order;
use App\Models\Region;
use App\Models\Driver;
use App\Models\Item;
use App\Models\Tenant;
use App\Models\User;
use App\Models\Vehicle;
use App\Models\VehicleDocument;
use App\Models\Warehouse;
use App\Models\Wms\Location;
use App\Models\Wms\LocationItem;
use App\Models\Zone;
use App\Services\Orders\OrderService;
use App\Services\TenantProvisioner;
use App\Services\Wms\ReceivingService;
use App\Services\Wms\StockService;
use App\Support\Tenancy\CurrentTenant;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Realistic demo data for a Baku distribution company, for evaluation and
 * training. Idempotent: does nothing when the tenant already has orders.
 */
class DemoData extends Command
{
    protected $signature = 'qsl:demo {tenant=demo : tenant slug} {--if-empty : silently skip when data exists}';

    protected $description = 'Fill a tenant with demo master data, stock and tomorrow\'s orders';

    private const ITEMS = [
        ['SU-05', 'Mineral su 0.5L', 'İçkilər', 0.52, 0.0006, 0.45, 'blok', 12],
        ['SU-15', 'Mineral su 1.5L', 'İçkilər', 1.55, 0.0018, 0.85, 'blok', 6],
        ['SU-5L', 'Su 5L', 'İçkilər', 5.1, 0.0062, 1.90, 'blok', 2],
        ['KOLA-1', 'Qazlı içki 1L', 'İçkilər', 1.05, 0.0012, 1.60, 'blok', 12],
        ['SIRE-1', 'Alma şirəsi 1L', 'İçkilər', 1.08, 0.0011, 2.20, 'qutu', 12],
        ['SIRE-2', 'Portağal şirəsi 1L', 'İçkilər', 1.08, 0.0011, 2.30, 'qutu', 12],
        ['CAY-100', 'Qara çay 100q', 'Çay-qəhvə', 0.12, 0.0004, 3.20, 'qutu', 24],
        ['CAY-250', 'Qara çay 250q', 'Çay-qəhvə', 0.28, 0.0009, 6.90, 'qutu', 12],
        ['QHV-200', 'Qəhvə 200q', 'Çay-qəhvə', 0.22, 0.0006, 9.50, 'qutu', 12],
        ['SUD-1', 'Süd 1L 3.2%', 'Süd məhsulları', 1.04, 0.0011, 1.95, 'qutu', 12],
        ['KEF-1', 'Kefir 1L', 'Süd məhsulları', 1.04, 0.0011, 1.85, 'qutu', 12],
        ['QAT-400', 'Qatıq 400q', 'Süd məhsulları', 0.42, 0.0005, 1.20, 'qutu', 16],
        ['PEN-300', 'Pendir 300q', 'Süd məhsulları', 0.31, 0.0004, 5.40, 'qutu', 10],
        ['UN-2', 'Un 2kq', 'Bakaleya', 2.02, 0.0028, 2.10, 'kisə', 10],
        ['DUY-1', 'Düyü 1kq', 'Bakaleya', 1.01, 0.0013, 2.80, 'kisə', 12],
        ['SEK-1', 'Şəkər 1kq', 'Bakaleya', 1.01, 0.0012, 1.70, 'kisə', 12],
        ['MAK-500', 'Makaron 500q', 'Bakaleya', 0.51, 0.0016, 1.10, 'qutu', 20],
        ['YAG-1', 'Günəbaxan yağı 1L', 'Bakaleya', 0.93, 0.0011, 3.40, 'qutu', 12],
        ['KON-400', 'Pomidor pastası 400q', 'Konservlər', 0.48, 0.0004, 1.90, 'qutu', 12],
        ['NOX-400', 'Noxud konservi 400q', 'Konservlər', 0.45, 0.0004, 1.60, 'qutu', 12],
        ['PEC-200', 'Peçenye 200q', 'Şirniyyat', 0.21, 0.0007, 1.50, 'qutu', 24],
        ['SOK-100', 'Şokolad 100q', 'Şirniyyat', 0.11, 0.0002, 2.40, 'qutu', 24],
        ['VAF-150', 'Vafli 150q', 'Şirniyyat', 0.16, 0.0005, 1.30, 'qutu', 24],
        ['CIP-150', 'Çips 150q', 'Qəlyanaltı', 0.16, 0.0015, 2.10, 'qutu', 18],
        ['SAB-90', 'Sabun 90q', 'Gigiyena', 0.1, 0.0001, 0.90, 'qutu', 48],
        ['SAM-400', 'Şampun 400ml', 'Gigiyena', 0.45, 0.0006, 4.50, 'qutu', 12],
        ['TOZ-3', 'Paltaryuyan toz 3kq', 'Məişət kimyası', 3.05, 0.0055, 9.90, 'qutu', 4],
        ['QAB-1', 'Qabyuyan maye 1L', 'Məişət kimyası', 1.08, 0.0012, 2.70, 'qutu', 12],
        ['KAG-8', 'Tualet kağızı 8 rulon', 'Gigiyena', 0.8, 0.012, 3.60, 'blok', 6],
        ['SAL-100', 'Salfet 100 əd', 'Gigiyena', 0.25, 0.0012, 1.10, 'qutu', 30],
    ];

    public function handle(CurrentTenant $current, TenantProvisioner $provisioner): int
    {
        $tenant = Tenant::query()->where('slug', $this->argument('tenant'))->first();
        if ($tenant === null) {
            $this->error('Tenant not found.');

            return self::FAILURE;
        }

        return $current->runAs($tenant, function () use ($tenant, $provisioner) {
            if (\App\Models\Order::query()->exists()) {
                if (! $this->option('if-empty')) {
                    $this->warn('Tenant already has orders — demo data not created.');
                }
            } else {
                mt_srand(20261023); // deterministic demo
                DB::transaction(fn () => $this->seed($tenant, $provisioner));
                $this->info('Demo data created for '.$tenant->name);
            }

            // Idempotent: keeps an existing demo tenant usable for the RMS grouping features.
            if (Warehouse::query()->where('code', 'MAIN')->exists()) {
                DB::transaction(fn () => $this->enrich());
            }

            return self::SUCCESS;
        });
    }

    /**
     * Regions, salesman codes, visit days, zone assignments, return orders
     * and a fresh order pool for the next day. Safe to run repeatedly.
     */
    private function enrich(): void
    {
        $warehouse = Warehouse::query()->where('code', 'MAIN')->first();
        $baku = Region::query()->firstOrCreate(['code' => 'LL'], ['name' => 'Bakı', 'color' => '#2563eb', 'warehouse_id' => $warehouse->id, 'sort' => 1]);
        Region::query()->firstOrCreate(['code' => 'AB'], ['name' => 'Abşeron', 'color' => '#16a34a', 'warehouse_id' => $warehouse->id, 'sort' => 2]);

        $salesmen = ['741', '744', '2665', '2667'];
        $districts = ['Nəsimi', 'Yasamal', 'Nərimanov', 'Xətai', 'Binəqədi', 'Nizami'];
        Customer::query()->where('code', 'like', '120.%')->orderBy('id')->get()->each(function (Customer $c, int $i) use ($baku, $salesmen, $districts) {
            $c->forceFill([
                'region_id' => $c->region_id ?? $baku->id,
                'salesman_code' => $c->salesman_code ?? $salesmen[$i % count($salesmen)],
                'district' => $c->district ?? $districts[$i % count($districts)],
                'delivery_days' => $c->delivery_days ?: ($i % 2 === 0 ? [1, 3, 5] : [2, 4, 6]),
            ])->saveQuietly();
        });
        // Tractors with a 33-pallet semi-trailer (one refrigerated), each with its own driver.
        // withTrashed: a demo vehicle the user deleted is not brought back.
        foreach ([
            ['10-QS-107', 'D7', 'Scania', 'R500', 'truck', 24000, 86, 'Ramil Hüseynov'],
            ['10-QS-108', 'D8', 'Volvo', 'FH 460', 'truck', 22000, 82, 'Səbuhi Nəsirov'],
            ['10-QS-109', 'D9', 'Mercedes-Benz', 'Actros (soyuducu qoşqu)', 'refrigerated', 22000, 76, 'Elnur Kərimov'],
        ] as $n => [$plate, $code, $brand, $model, $type, $kg, $m3, $driverName]) {
            $vehicle = Vehicle::withTrashed()->firstOrCreate(['plate' => $plate], [
                'name' => "{$brand} {$model}", 'brand' => $brand, 'model' => $model, 'type' => $type,
                'warehouse_id' => $warehouse->id, 'region_id' => $baku->id,
                'capacity_kg' => $kg, 'capacity_m3' => $m3, 'capacity_pallets' => 33, 'is_refrigerated' => $type === 'refrigerated',
                'fuel_type' => 'dizel', 'fuel_norm_l100' => 32, 'odometer_km' => 180000 + $n * 35000,
                'insurance_expires_at' => now()->addDays(120 + $n * 30), 'inspection_expires_at' => now()->addDays(90 + $n * 30),
            ]);
            Driver::withTrashed()->firstOrCreate(['code' => $code], [
                'name' => $driverName, 'phone' => '+99450'.(5550107 + $n), 'warehouse_id' => $warehouse->id, 'region_id' => $baku->id,
                'default_vehicle_id' => $vehicle->id, 'license_expires_at' => now()->addYears(3), 'shift_start' => '07:00', 'shift_end' => '19:00',
            ]);
        }

        Vehicle::query()->whereNull('region_id')->update(['region_id' => $baku->id]);
        Driver::query()->whereNull('region_id')->update(['region_id' => $baku->id]);

        // Each demo zone gets the vehicle / driver pair with the same index.
        $vehicles = Vehicle::query()->where('plate', 'like', '10-QS-%')->orderBy('plate')->get();
        Zone::query()->whereIn('code', ['NSM', 'NRM', 'XTS', 'BNQ'])->orderBy('id')->get()->each(function (Zone $zone, int $i) use ($vehicles) {
            if (! $zone->vehicles()->exists() && ($vehicle = $vehicles->get($i))) {
                $zone->vehicles()->attach($vehicle->id);
                if ($driver = Driver::query()->where('default_vehicle_id', $vehicle->id)->first()) {
                    $zone->drivers()->syncWithoutDetaching([$driver->id]);
                }
            }
        });

        $orders = app(OrderService::class);
        Order::query()->whereNull('region_id')->update(['region_id' => $baku->id]);
        Order::query()->whereNull('salesman_code')->whereNotNull('customer_id')->with('customer:id,salesman_code')->get()
            ->each(fn (Order $o) => $o->forceFill(['salesman_code' => $o->customer?->salesman_code])->saveQuietly());

        // A fresh pool for tomorrow (orders + a few returns) so planning can always be tried.
        $day = now()->addDay();
        $customers = Customer::query()->where('code', 'like', '120.%')->orderBy('id')->get();
        $items = Item::query()->whereIn('sku', array_column(self::ITEMS, 0))->with('units')->orderBy('id')->get()->values();
        if ($customers->isEmpty() || $items->isEmpty()) {
            return;
        }
        mt_srand((int) $day->format('Ymd'));
        for ($o = 1; $o <= 36; $o++) {
            $return = $o > 30;
            $externalId = 'DEMO-'.$day->format('ymd').'-'.str_pad((string) $o, 3, '0', STR_PAD_LEFT);
            if (Order::query()->fromSource('erp', $externalId)->exists()) {
                continue;
            }
            $customer = $customers[($o * 7 + (int) $day->format('d')) % $customers->count()];
            $lines = [];
            foreach ((array) array_rand($items->all(), $return ? 1 : mt_rand(2, 4)) as $idx) {
                $item = $items[$idx];
                $case = $item->units->first();
                $lines[] = ['sku' => $item->sku, 'unit' => $case?->unit ?? 'ədəd', 'quantity' => $return ? 1 : mt_rand(1, 3),
                    'unit_price' => round((float) $item->price * (float) ($case?->factor ?? 1), 2)];
            }
            $orders->upsert([
                'external_id' => $externalId,
                'number' => ($return ? 'S305.' : 'S407.').$day->format('dmy').'.'.str_pad((string) $o, 4, '0', STR_PAD_LEFT),
                'type' => $return ? 'return' : 'delivery',
                'customer_code' => $customer->code,
                'warehouse_code' => 'MAIN',
                'region_code' => 'LL',
                'order_date' => now()->toDateString(),
                'delivery_date' => $day->toDateString(),
                'payment_method' => ! $return && $customer->payment_terms === 'cash' ? 'cash' : 'credit',
                'lines' => $lines,
            ], 'erp', 'import');
        }
    }

    private function seed(Tenant $tenant, TenantProvisioner $provisioner): void
    {
        $password = (string) config('qsl.seed.demo_password');
        if (strlen($password) < 12) {
            throw new \RuntimeException('Set a strong SEED_DEMO_PASSWORD (12+ chars) before creating demo users.');
        }

        $warehouse = Warehouse::query()->firstOrCreate(['code' => 'MAIN'], [
            'name' => 'Bakı Mərkəzi Anbar', 'address' => 'Binəqədi şossesi 12', 'city' => 'Bakı', 'lat' => 40.4632, 'lng' => 49.8268,
        ]);

        $zones = [
            ['NSM', 'Nəsimi – Yasamal', '#2563eb', [[49.80, 40.36], [49.86, 40.36], [49.86, 40.42], [49.80, 40.42], [49.80, 40.36]]],
            ['NRM', 'Nərimanov – Nizami', '#16a34a', [[49.86, 40.38], [49.93, 40.38], [49.93, 40.44], [49.86, 40.44], [49.86, 40.38]]],
            ['XTS', 'Xətai – Sabunçu', '#ea580c', [[49.86, 40.34], [49.98, 40.34], [49.98, 40.38], [49.86, 40.38], [49.86, 40.34]]],
            ['BNQ', 'Binəqədi – Yasamal şimal', '#9333ea', [[49.78, 40.42], [49.86, 40.42], [49.86, 40.48], [49.78, 40.48], [49.78, 40.42]]],
        ];
        foreach ($zones as [$code, $name, $color, $ring]) {
            Zone::query()->firstOrCreate(['code' => $code], [
                'name' => $name, 'color' => $color, 'warehouse_id' => $warehouse->id, 'delivery_days' => [1, 2, 3, 4, 5, 6],
                'polygon' => ['type' => 'Polygon', 'coordinates' => [$ring]],
            ]);
        }

        $shopTypes = ['Market', 'Supermarket', 'Ərzaq', 'Minimarket', 'Dükan'];
        $streets = ['Nizami küç.', 'Füzuli küç.', 'Azadlıq pr.', 'Atatürk pr.', 'Təbriz küç.', 'Babək pr.', 'Qara Qarayev pr.', 'Həsən bəy Zərdabi küç.', 'Şərifzadə küç.', 'Moskva pr.'];
        $customers = [];
        for ($i = 1; $i <= 40; $i++) {
            $customers[] = Customer::query()->firstOrCreate(['code' => sprintf('120.%03d', $i)], [
                'name' => $shopTypes[$i % count($shopTypes)].' #'.$i,
                'address' => $streets[$i % count($streets)].' '.mt_rand(1, 180),
                'city' => 'Bakı',
                'phone' => '+99450'.mt_rand(1000000, 9999999),
                'lat' => round(40.355 + mt_rand(0, 1150) / 10000, 6),
                'lng' => round(49.79 + mt_rand(0, 1700) / 10000, 6),
                'window_from' => $i % 4 === 0 ? '10:00' : '09:00',
                'window_to' => $i % 5 === 0 ? '13:00' : '18:00',
                'service_minutes' => 8 + $i % 3 * 4,
                'payment_terms' => $i % 3 === 0 ? 'cash' : 'credit',
            ]);
        }

        $items = [];
        foreach (self::ITEMS as $k => [$sku, $name, $category, $kg, $m3, $price, $caseUnit, $perCase]) {
            $item = Item::query()->firstOrCreate(['sku' => $sku], [
                'name' => $name, 'category' => $category, 'unit' => 'ədəd', 'weight_kg' => $kg, 'volume_m3' => $m3, 'price' => $price,
                'barcode' => '476'.str_pad((string) (1000000000 + $k * 7919), 10, '0', STR_PAD_LEFT),
                'track_lots' => $category === 'Süd məhsulları', 'track_expiry' => $category === 'Süd məhsulları',
            ]);
            $item->units()->firstOrCreate(['unit' => $caseUnit], ['factor' => $perCase, 'barcode' => '1'.$item->barcode]);
            $items[] = $item;
        }

        $vehicles = [];
        foreach ([['10-QS-101', 'Ford Transit', 1500, 11], ['10-QS-102', 'Ford Transit', 1500, 11], ['10-QS-103', 'Isuzu NPR', 3000, 22], ['10-QS-104', 'Isuzu NPR', 3000, 22], ['10-QS-105', 'Hyundai Porter', 1000, 8], ['10-QS-106', 'Isuzu NQR (soyuducu)', 2500, 18]] as $n => [$plate, $model, $kg, $m3]) {
            $vehicles[] = Vehicle::query()->firstOrCreate(['plate' => $plate], [
                'name' => $model, 'type' => $n === 5 ? 'refrigerated' : ($kg >= 2500 ? 'truck' : 'van'), 'warehouse_id' => $warehouse->id,
                'capacity_kg' => $kg, 'capacity_m3' => $m3, 'is_refrigerated' => $n === 5, 'fuel_type' => 'dizel', 'fuel_norm_l100' => $kg >= 2500 ? 14 : 10,
                'odometer_km' => 40000 + $n * 9000, 'insurance_expires_at' => now()->addDays(10 + $n * 40), 'inspection_expires_at' => now()->addDays(25 + $n * 30),
            ]);
        }
        VehicleDocument::query()->firstOrCreate(['vehicle_id' => $vehicles[0]->id, 'type' => 'insurance'], ['number' => 'SQ-2026-1101', 'expires_at' => now()->addDays(12)]);

        $names = ['Elçin Məmmədov', 'Rauf Həsənov', 'Vüsal Quliyev', 'Kamran Əliyev', 'Tural İsmayılov', 'Orxan Babayev'];
        foreach ($names as $n => $name) {
            $email = 'driver'.($n + 1).'@demo.qsl.local';
            $user = User::query()->where('email', $email)->first()
                ?? $provisioner->createUser($tenant, ['name' => $name, 'email' => $email, 'password' => $password], ['driver']);
            $driver = Driver::query()->firstOrCreate(['code' => 'D'.($n + 1)], [
                'name' => $name, 'phone' => '+99455'.mt_rand(1000000, 9999999), 'warehouse_id' => $warehouse->id,
                'default_vehicle_id' => $vehicles[$n]->id, 'license_expires_at' => now()->addYears(2), 'shift_start' => '08:00', 'shift_end' => '19:00',
            ]);
            $driver->forceFill(['user_id' => $user->id])->save();
        }

        foreach ([['dispatcher', 'Dispetçer Aysel', 'dispatcher@demo.qsl.local'], ['warehouse_manager', 'Anbar müdiri Nicat', 'wms@demo.qsl.local'], ['warehouse_worker', 'Anbardar Samir', 'picker@demo.qsl.local'], ['fleet_manager', 'Avtopark rəhbəri Ramin', 'fleet@demo.qsl.local']] as [$role, $name, $email]) {
            User::query()->where('email', $email)->exists() || $provisioner->createUser($tenant, ['name' => $name, 'email' => $email, 'password' => $password], [$role]);
        }

        // Warehouse layout: 3 pick aisles × 5 racks × 2 levels (S-shaped walk) + 10 reserve bins.
        $seq = 0;
        $pickBins = [];
        foreach (['A', 'B', 'C'] as $a => $aisle) {
            $racks = range(1, 5);
            if ($a % 2 === 1) {
                $racks = array_reverse($racks);
            }
            foreach ($racks as $rack) {
                foreach ([1, 2] as $level) {
                    $pickBins[] = Location::query()->firstOrCreate(['warehouse_id' => $warehouse->id, 'code' => sprintf('%s-%02d-%d', $aisle, $rack, $level)], [
                        'type' => 'pick', 'zone' => 'PICK', 'aisle' => $aisle, 'rack' => (string) $rack, 'level' => (string) $level, 'walk_sequence' => ++$seq * 10,
                    ]);
                }
            }
        }
        $reserve = [];
        for ($r = 1; $r <= 10; $r++) {
            $reserve[] = Location::query()->firstOrCreate(['warehouse_id' => $warehouse->id, 'code' => sprintf('R-%02d', $r)], [
                'type' => 'storage', 'zone' => 'RESERVE', 'walk_sequence' => 1000 + $r * 10,
            ]);
        }

        $stock = app(StockService::class);
        foreach ($items as $k => $item) {
            $bin = $pickBins[$k % count($pickBins)];
            LocationItem::query()->firstOrCreate(['location_id' => $bin->id, 'item_id' => $item->id], ['min_qty' => 24, 'max_qty' => 240]);
            $perCase = self::ITEMS[$k][7];
            if ($item->track_lots) {
                $stock->receive($item, $bin, $perCase * 8, $stock->lot($item, 'L'.now()->format('md').'A', now()->addDays(6)->toDateString()));
                $stock->receive($item, $reserve[$k % 10], $perCase * 30, $stock->lot($item, 'L'.now()->format('md').'B', now()->addDays(20)->toDateString()));
            } else {
                $stock->receive($item, $bin, $perCase * 15, null);
                $stock->receive($item, $reserve[$k % 10], $perCase * 60, null);
            }
        }

        app(ReceivingService::class)->create([
            'warehouse_id' => $warehouse->id, 'supplier_name' => 'Demo Təchizatçı MMC', 'expected_at' => now()->addDay()->toDateString(),
            'external_id' => 'PO-DEMO-1', 'source' => 'erp',
            'lines' => [
                ['item_id' => $items[0]->id, 'expected_qty' => 240],
                ['item_id' => $items[9]->id, 'expected_qty' => 120, 'lot_no' => 'L-NEW-1', 'expiry_date' => now()->addDays(14)->toDateString()],
            ],
        ]);

        $orders = app(OrderService::class);
        $tomorrow = now()->addDay()->toDateString();
        for ($o = 1; $o <= 60; $o++) {
            $customer = $customers[($o * 7) % count($customers)];
            $lines = [];
            foreach (array_rand($items, mt_rand(2, 5)) as $idx) {
                $useCase = mt_rand(0, 1) === 1;
                $lines[] = [
                    'sku' => $items[$idx]->sku,
                    'unit' => $useCase ? self::ITEMS[$idx][6] : 'ədəd',
                    'quantity' => $useCase ? mt_rand(1, 3) : mt_rand(2, 12),
                    'unit_price' => round(self::ITEMS[$idx][5] * ($useCase ? self::ITEMS[$idx][7] : 1), 2),
                ];
            }
            $orders->upsert([
                'external_id' => 'DEMO-'.str_pad((string) $o, 4, '0', STR_PAD_LEFT),
                'number' => 'SS-'.now()->format('ymd').'-'.str_pad((string) $o, 3, '0', STR_PAD_LEFT),
                'customer_code' => $customer->code,
                'warehouse_code' => 'MAIN',
                'delivery_date' => $tomorrow,
                'payment_method' => $customer->payment_terms === 'cash' ? 'cash' : 'credit',
                'lines' => $lines,
            ], 'erp', 'import');
        }
    }
}
