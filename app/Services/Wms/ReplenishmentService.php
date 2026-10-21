<?php

namespace App\Services\Wms;

use App\Models\Wms\LocationItem;
use App\Models\Wms\StockLevel;
use App\Models\Wms\WarehouseTask;
use Illuminate\Support\Facades\DB;

/** Min/max replenishment of fixed pick faces from reserve storage (FEFO). */
class ReplenishmentService
{
    public function __construct(private StockService $stock)
    {
    }

    /** @return int number of tasks created */
    public function run(?int $warehouseId = null): int
    {
        $created = 0;
        $faces = LocationItem::query()->with(['location', 'item'])->where('min_qty', '>', 0)
            ->whereHas('location', fn ($q) => $q->where('is_active', true)->when($warehouseId, fn ($q) => $q->where('warehouse_id', $warehouseId)))
            ->get();

        foreach ($faces as $face) {
            $onHand = (float) StockLevel::query()->where('location_id', $face->location_id)->where('item_id', $face->item_id)
                ->where('status', 'available')->sum('quantity');
            $incoming = (float) WarehouseTask::query()->where('type', 'replenish')->where('to_location_id', $face->location_id)
                ->where('item_id', $face->item_id)->whereIn('status', ['open', 'in_progress'])->sum('quantity');

            if ($onHand + $incoming >= $face->min_qty) {
                continue;
            }
            $need = max($face->max_qty, $face->min_qty) - $onHand - $incoming;

            $sources = StockLevel::query()->select('stock_levels.*')
                ->join('locations', 'locations.id', '=', 'stock_levels.location_id')
                ->leftJoin('lots', 'lots.id', '=', 'stock_levels.lot_id')
                ->where('stock_levels.warehouse_id', $face->location->warehouse_id)
                ->where('stock_levels.item_id', $face->item_id)
                ->where('stock_levels.status', 'available')
                ->where('stock_levels.location_id', '!=', $face->location_id)
                ->where('locations.type', 'storage')
                ->whereColumn('stock_levels.quantity', '>', 'stock_levels.reserved_qty')
                ->orderByRaw('CASE WHEN lots.expiry_date IS NULL THEN 1 ELSE 0 END')
                ->orderBy('lots.expiry_date')
                ->orderBy('locations.walk_sequence')
                ->get();

            foreach ($sources as $level) {
                if ($need <= 1e-9) {
                    break;
                }
                $take = round(min($need, $level->freeQty()), 3);
                DB::transaction(function () use ($level, $take, $face, &$created) {
                    $this->stock->reserve($level, $take);
                    WarehouseTask::query()->create([
                        'warehouse_id' => $level->warehouse_id,
                        'type' => 'replenish',
                        'item_id' => $level->item_id,
                        'lot_id' => $level->lot_id,
                        'from_location_id' => $level->location_id,
                        'to_location_id' => $face->location_id,
                        'quantity' => $take,
                    ]);
                    $created++;
                });
                $need -= $take;
            }
        }

        return $created;
    }
}
