<?php

namespace App\Services\Wms;

use App\Models\Item;
use App\Models\Warehouse;
use App\Models\Wms\Location;
use App\Models\Wms\Lot;
use App\Models\Wms\StockLevel;
use App\Models\Wms\StockMovement;
use App\Services\Webhooks\WebhookDispatcher;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

/**
 * The only place stock quantities change. Every mutation locks the
 * affected location rows (serialising concurrent scanners on the same bin),
 * checks free / reserved quantity and appends an immutable ledger entry.
 * Quantities are in the item's base unit.
 */
class StockService
{
    private const EPSILON = 0.0005;

    public function __construct(private WebhookDispatcher $webhooks)
    {
    }

    public function lot(Item $item, ?string $lotNo, ?string $expiry = null): ?Lot
    {
        if (blank($lotNo)) {
            return null;
        }

        $lot = Lot::query()->firstOrCreate(['item_id' => $item->id, 'lot_no' => $lotNo], ['expiry_date' => $expiry]);
        if ($expiry !== null && $lot->expiry_date === null) {
            $lot->update(['expiry_date' => $expiry]);
        }

        return $lot;
    }

    /** Put new stock into a location (receipt, found goods, returns). */
    public function receive(Item $item, Location $to, float $qty, ?Lot $lot, string $type = 'receipt', ?Model $reference = null, array $opts = []): StockMovement
    {
        $this->assertPositive($qty);

        return DB::transaction(function () use ($item, $to, $qty, $lot, $type, $reference, $opts) {
            $this->lockLocations([$to->id]);
            $status = $opts['status'] ?? 'available';
            $level = $this->level($to, $item, $lot, $status);
            $level->quantity = round($level->quantity + $qty, 3);
            $level->save();

            return $this->record($item, $lot, null, $to, $qty, $type, $reference, $opts + ['to_status' => $status]);
        });
    }

    /**
     * Move stock between locations. With consume_reserved the quantity comes
     * out of the source's reservation (picking); otherwise only free stock moves.
     */
    public function move(Item $item, Location $from, Location $to, float $qty, ?Lot $lot, string $type = 'transfer', ?Model $reference = null, array $opts = []): StockMovement
    {
        $this->assertPositive($qty);
        if ($from->warehouse_id !== $to->warehouse_id) {
            throw new StockException(__('Anbarlar arası köçürmə üçün transfer sənədindən istifadə edin.'), 'cross_warehouse');
        }

        return DB::transaction(function () use ($item, $from, $to, $qty, $lot, $type, $reference, $opts) {
            $this->lockLocations([$from->id, $to->id]);
            $fromStatus = $opts['from_status'] ?? 'available';
            $toStatus = $opts['to_status'] ?? $fromStatus;

            $this->take($from, $item, $lot, $fromStatus, $qty, (bool) ($opts['consume_reserved'] ?? false));

            $target = $this->level($to, $item, $lot, $toStatus);
            $target->quantity = round($target->quantity + $qty, 3);
            if (! empty($opts['reserve_at_target'])) {
                $target->reserved_qty = round($target->reserved_qty + $qty, 3);
            }
            $target->save();

            return $this->record($item, $lot, $from, $to, $qty, $type, $reference, $opts + ['from_status' => $fromStatus, 'to_status' => $toStatus]);
        });
    }

    /** Stock leaves the warehouse (shipment, write-off). */
    public function remove(Item $item, Location $from, float $qty, ?Lot $lot, string $type = 'ship', ?Model $reference = null, array $opts = []): StockMovement
    {
        $this->assertPositive($qty);

        return DB::transaction(function () use ($item, $from, $qty, $lot, $type, $reference, $opts) {
            $this->lockLocations([$from->id]);
            $status = $opts['from_status'] ?? 'available';
            $this->take($from, $item, $lot, $status, $qty, (bool) ($opts['consume_reserved'] ?? false));

            return $this->record($item, $lot, $from, null, $qty, $type, $reference, $opts + ['from_status' => $status]);
        });
    }

    /** Set the on-hand quantity of a bin (stock count / manual correction). */
    public function setQuantity(Item $item, Location $location, ?Lot $lot, float $newQty, string $type = 'adjust', ?Model $reference = null, array $opts = []): ?StockMovement
    {
        if ($newQty < 0) {
            throw new StockException(__('Miqdar mənfi ola bilməz.'), 'negative');
        }

        return DB::transaction(function () use ($item, $location, $lot, $newQty, $type, $reference, $opts) {
            $this->lockLocations([$location->id]);
            $status = $opts['status'] ?? 'available';
            $level = $this->level($location, $item, $lot, $status);
            $delta = round($newQty - $level->quantity, 3);
            if (abs($delta) < self::EPSILON) {
                return null;
            }

            $level->quantity = round($newQty, 3);
            $level->reserved_qty = min($level->reserved_qty, $level->quantity);
            $level->save();

            $movement = $delta > 0
                ? $this->record($item, $lot, null, $location, $delta, $type, $reference, $opts + ['to_status' => $status])
                : $this->record($item, $lot, $location, null, -$delta, $type, $reference, $opts + ['from_status' => $status]);

            $this->webhooks->dispatch('stock.adjusted', [
                'sku' => $item->sku, 'external_id' => $item->external_id, 'warehouse_id' => $location->warehouse_id,
                'location' => $location->code, 'lot' => $lot?->lot_no, 'delta' => $delta, 'quantity' => $level->quantity, 'type' => $type,
            ]);

            return $movement;
        });
    }

    /** Change the stock status (available ↔ qc / damaged / blocked) in place. */
    public function changeStatus(Item $item, Location $location, ?Lot $lot, float $qty, string $from, string $to, ?Model $reference = null, array $opts = []): StockMovement
    {
        return $this->move($item, $location, $location, $qty, $lot, 'status', $reference, $opts + ['from_status' => $from, 'to_status' => $to]);
    }

    public function reserve(StockLevel $level, float $qty): void
    {
        DB::transaction(function () use ($level, $qty) {
            $this->lockLocations([$level->location_id]);
            $level->refresh();
            if ($level->freeQty() + self::EPSILON < $qty) {
                throw new StockException(__('Rezerv üçün kifayət qədər sərbəst stok yoxdur.'), 'insufficient');
            }
            $level->reserved_qty = round($level->reserved_qty + $qty, 3);
            $level->save();
        });
    }

    public function release(int $locationId, int $itemId, ?int $lotId, float $qty, string $status = 'available'): void
    {
        DB::transaction(function () use ($locationId, $itemId, $lotId, $qty, $status) {
            $this->lockLocations([$locationId]);
            $level = StockLevel::query()->where('location_id', $locationId)->where('item_id', $itemId)
                ->where('lot_id', $lotId)->where('status', $status)->first();
            if ($level) {
                $level->reserved_qty = max(0, round($level->reserved_qty - $qty, 3));
                $level->save();
            }
        });
    }

    /** On-hand / reserved / free per item for a warehouse (available status only). */
    public function availability(Warehouse $warehouse, Item $item): array
    {
        $row = StockLevel::query()->where('warehouse_id', $warehouse->id)->where('item_id', $item->id)->where('status', 'available')
            ->selectRaw('COALESCE(SUM(quantity),0) as qty, COALESCE(SUM(reserved_qty),0) as reserved')->first();

        return ['on_hand' => round((float) $row->qty, 3), 'reserved' => round((float) $row->reserved, 3), 'free' => round((float) $row->qty - (float) $row->reserved, 3)];
    }

    /** Location of a given type, created on first use (RECV, STAGE ...). */
    public function systemLocation(int $warehouseId, string $type): Location
    {
        $codes = ['receiving' => 'RECV', 'staging' => 'STAGE', 'damaged' => 'DMG', 'returns' => 'RET', 'quarantine' => 'QC'];

        return Location::query()->where('warehouse_id', $warehouseId)->where('type', $type)->where('is_active', true)->orderBy('id')->first()
            ?? Location::query()->create([
                'warehouse_id' => $warehouseId,
                'code' => $codes[$type] ?? strtoupper($type),
                'type' => $type,
                'is_pickable' => false,
            ]);
    }

    // ------------------------------------------------------------------

    private function take(Location $from, Item $item, ?Lot $lot, string $status, float $qty, bool $consumeReserved): void
    {
        $level = StockLevel::query()->where('location_id', $from->id)->where('item_id', $item->id)
            ->where('lot_id', $lot?->id)->where('status', $status)->first();

        $available = $level === null ? 0.0 : ($consumeReserved ? $level->quantity : $level->freeQty());
        if ($level === null || $available + self::EPSILON < $qty) {
            throw new StockException(__(':loc yerində ":item" üçün kifayət qədər stok yoxdur (mövcud: :a, tələb: :q).', [
                'loc' => $from->code, 'item' => $item->name, 'a' => round($available, 3), 'q' => round($qty, 3),
            ]), 'insufficient');
        }

        $level->quantity = round($level->quantity - $qty, 3);
        if ($consumeReserved) {
            $level->reserved_qty = max(0, round($level->reserved_qty - $qty, 3));
        }
        $level->reserved_qty = min($level->reserved_qty, $level->quantity);
        $level->save();
    }

    private function level(Location $location, Item $item, ?Lot $lot, string $status): StockLevel
    {
        return StockLevel::query()->where('location_id', $location->id)->where('item_id', $item->id)
            ->where('lot_id', $lot?->id)->where('status', $status)->first()
            ?? new StockLevel([
                'warehouse_id' => $location->warehouse_id,
                'location_id' => $location->id,
                'item_id' => $item->id,
                'lot_id' => $lot?->id,
                'status' => $status,
            ]);
    }

    private function lockLocations(array $ids): void
    {
        $ids = array_values(array_unique($ids));
        sort($ids); // consistent lock order prevents deadlocks
        Location::query()->whereIn('id', $ids)->orderBy('id')->lockForUpdate()->get(['id']);
    }

    private function record(Item $item, ?Lot $lot, ?Location $from, ?Location $to, float $qty, string $type, ?Model $reference, array $opts): StockMovement
    {
        return StockMovement::query()->create([
            'warehouse_id' => ($from ?? $to)->warehouse_id,
            'item_id' => $item->id,
            'lot_id' => $lot?->id,
            'from_location_id' => $from?->id,
            'to_location_id' => $to?->id,
            'quantity' => round($qty, 3),
            'type' => $type,
            'from_status' => $opts['from_status'] ?? null,
            'to_status' => $opts['to_status'] ?? null,
            'reference_type' => $reference?->getMorphClass(),
            'reference_id' => $reference?->getKey(),
            'reason_id' => $opts['reason_id'] ?? null,
            'user_id' => $opts['user_id'] ?? auth()->id(),
            'note' => isset($opts['note']) ? mb_substr($opts['note'], 0, 255) : null,
        ]);
    }

    private function assertPositive(float $qty): void
    {
        if ($qty <= 0) {
            throw new StockException(__('Miqdar müsbət olmalıdır.'), 'invalid_qty');
        }
    }
}
