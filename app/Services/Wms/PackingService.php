<?php

namespace App\Services\Wms;

use App\Enums\OrderStatus;
use App\Models\Order;
use App\Models\OrderLine;
use App\Models\Tenant;
use App\Models\Wms\Package;
use App\Models\Wms\PickList;
use App\Support\Tenancy\CurrentTenant;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/** Boxes and pallets with SSCC labels, scanned one by one when loading. */
class PackingService
{
    /** GS1 "restricted circulation" range: valid inside the company, replaced by its own prefix if it has one. */
    private const INTERNAL_PREFIX = '2000000';

    private const PACKABLE = [OrderStatus::Planned, OrderStatus::Picking, OrderStatus::Picked];

    public function __construct(private CurrentTenant $current, private PickingService $picking)
    {
    }

    /**
     * Add $count packages to an order; with $contents (order line id =>
     * quantity) exactly one package holding those goods.
     *
     * @param  array<int, float>  $contents
     * @return Collection<int, Package>
     */
    public function pack(Order $order, int $count = 1, string $type = 'box', ?float $weightKg = null, array $contents = [], ?int $userId = null): Collection
    {
        if (! in_array($order->status, self::PACKABLE, true)) {
            throw new StockException(__('":n" sifarişi bu statusda qablaşdırıla bilməz.', ['n' => $order->number]), 'not_packable');
        }
        if ($count < 1 || $count > 500 || ! isset(Package::TYPES[$type])) {
            throw new StockException(__('Qablaşma sayı 1 ilə 500 arasında olmalıdır.'), 'invalid_count');
        }

        return DB::transaction(function () use ($order, $count, $type, $weightKg, $contents, $userId) {
            // One counter per company: lock it so two packers never get the same number.
            Tenant::query()->whereKey($this->current->id())->lockForUpdate()->first();
            $lines = $contents === [] ? null : $this->contents($order, $contents);
            $serial = (int) Package::query()->max('serial');
            $no = (int) Package::query()->where('order_id', $order->id)->max('no');

            return collect(range(1, $lines === null ? $count : 1))->map(fn (int $i) => Package::query()->create([
                'order_id' => $order->id, 'serial' => $serial + $i, 'sscc' => $this->sscc($serial + $i), 'type' => $type,
                'no' => $no + $i, 'weight_kg' => $weightKg, 'contents' => $lines, 'created_by' => $userId,
            ]));
        });
    }

    /** Labels for every order of a list that has none: as many as the order has boxes. */
    public function packAll(PickList $list, ?int $userId = null): int
    {
        $orders = Order::query()->where('trip_id', $list->trip_id)->whereIn('status', self::PACKABLE)
            ->whereNotIn('id', Package::query()->select('order_id'))->orderBy('id')->get()
            ->reject(fn (Order $o) => $o->type->isCollected());

        return $orders->sum(fn (Order $o) => $this->pack($o, min(500, max(1, (int) ceil($o->total_boxes))), userId: $userId)->count());
    }

    public function remove(Package $package): void
    {
        if ($package->loaded_at !== null) {
            throw new StockException(__('Yüklənmiş qablaşma silinə bilməz.'), 'loaded');
        }
        $package->delete();
    }

    /**
     * Dock scan of a label. The order is loaded with its last package.
     *
     * @return array{package: Package, order: Order, loaded: int, total: int}
     */
    public function load(PickList $list, Package $package, ?int $userId = null): array
    {
        return DB::transaction(function () use ($list, $package, $userId) {
            // Two scanners on the same order: the one that comes second must see the first one's package.
            $order = Order::query()->lockForUpdate()->findOrFail($package->order_id);
            if ($order->trip_id !== $list->trip_id) {
                throw new StockException(__('Bu qablaşma başqa reysindir (sifariş :n).', ['n' => $order->number]), 'wrong_trip');
            }
            if ($order->status !== OrderStatus::Picked && $order->status !== OrderStatus::Loaded) {
                throw new StockException(__('Sifariş ":n" hələ yığılmayıb.', ['n' => $order->number]), 'not_picked');
            }
            $package->refresh();
            if ($package->loaded_at === null) {
                $package->update(['loaded_at' => now(), 'loaded_by' => $userId]);
            }
            $all = Package::query()->where('order_id', $order->id)->get(['id', 'loaded_at']);
            $loaded = $all->whereNotNull('loaded_at')->count();
            if ($loaded === $all->count()) {
                $order = $this->picking->loadOrder($list, $order, $userId);
            }

            return ['package' => $package, 'order' => $order, 'loaded' => $loaded, 'total' => $all->count()];
        });
    }

    /** Accepts the bare SSCC and what scanners add to it: "]C1", "(00)" or a leading "00". */
    public static function normalizeScan(string $code): ?string
    {
        $digits = preg_replace('/^\](C1|C0|e0|d2)/', '', trim($code));
        $digits = preg_replace('/[^\d]/', '', $digits);
        if (strlen($digits) === 20 && str_starts_with($digits, '00')) {
            $digits = substr($digits, 2);
        }

        return strlen($digits) === 18 && self::checkDigit(substr($digits, 0, 17)) === (int) $digits[17] ? $digits : null;
    }

    public static function find(string $code): ?Package
    {
        $sscc = self::normalizeScan($code);

        return $sscc === null ? null : Package::query()->where('sscc', $sscc)->first();
    }

    private function sscc(int $serial): string
    {
        $prefix = (string) $this->current->getOrFail()->setting('wms.gs1_prefix', self::INTERNAL_PREFIX);
        if (preg_match('/^\d{7,10}$/', $prefix) !== 1) {
            $prefix = self::INTERNAL_PREFIX;
        }
        $length = 16 - strlen($prefix);
        $extension = intdiv($serial, 10 ** $length);
        if ($extension > 9) {
            throw new StockException(__('SSCC nömrələri bitib: GS1 prefiksini dəyişin.'), 'sscc_exhausted');
        }
        $body = $extension.$prefix.str_pad((string) ($serial % 10 ** $length), $length, '0', STR_PAD_LEFT);

        return $body.self::checkDigit($body);
    }

    /** GS1 mod 10: weights 3,1,3,… from the right. */
    public static function checkDigit(string $digits): int
    {
        $sum = 0;
        foreach (array_reverse(str_split($digits)) as $i => $d) {
            $sum += (int) $d * ($i % 2 === 0 ? 3 : 1);
        }

        return (10 - $sum % 10) % 10;
    }

    /** @param array<int, float> $contents @return list<array{line_id: int, sku: string|null, name: string, unit: string|null, qty: float}> */
    private function contents(Order $order, array $contents): array
    {
        $packed = $this->packed($order);
        $rows = [];
        foreach ($order->lines()->whereIn('id', array_keys($contents))->get() as $line) {
            $qty = round((float) $contents[$line->id], 3);
            if ($qty <= 0) {
                continue;
            }
            $left = round($this->available($line) - ($packed[$line->id] ?? 0), 3);
            if ($qty > $left + 1e-9) {
                throw new StockException(__('":n" üçün ən çox :q qablaşdırıla bilər.', ['n' => $line->name, 'q' => max(0, $left)]), 'invalid_qty');
            }
            $rows[] = ['line_id' => $line->id, 'sku' => $line->sku, 'name' => $line->name, 'unit' => $line->unit, 'qty' => $qty];
        }

        return $rows !== [] ? $rows : throw new StockException(__('Qutuya ən azı bir məhsul qoyun.'), 'empty');
    }

    /** What is still to be packed, line by line. @return array<int, float> */
    public function remaining(Order $order): array
    {
        $packed = $this->packed($order);

        return $order->lines()->get()->mapWithKeys(fn (OrderLine $l) => [$l->id => max(0, round($this->available($l) - ($packed[$l->id] ?? 0), 3))])->all();
    }

    /** Picked goods, or the ordered quantity while picking has not reached the line. */
    private function available(OrderLine $line): float
    {
        return (float) ($line->picked_qty ?? $line->quantity);
    }

    /** @return array<int, float> */
    private function packed(Order $order): array
    {
        return Package::query()->where('order_id', $order->id)->get()->flatMap(fn (Package $p) => $p->contents ?? [])
            ->groupBy('line_id')->map(fn (Collection $rows) => (float) $rows->sum('qty'))->all();
    }
}
