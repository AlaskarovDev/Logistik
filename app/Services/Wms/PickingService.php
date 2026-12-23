<?php

namespace App\Services\Wms;

use App\Enums\OrderStatus;
use App\Enums\TripStatus;
use App\Models\Order;
use App\Models\OrderLine;
use App\Models\Trip;
use App\Models\Wms\Location;
use App\Models\Wms\Package;
use App\Models\Wms\PickList;
use App\Models\Wms\StockLevel;
use App\Models\Wms\WarehouseTask;
use App\Services\Orders\OrderService;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Route-driven picking: one pick list per trip, stock allocated FEFO and
 * reserved, tasks sequenced by bin walk order, picked goods moved to the
 * staging lane, then loaded (shipped) order by order.
 */
class PickingService
{
    public function __construct(private StockService $stock, private OrderService $orders)
    {
    }

    public function createForTrip(Trip $trip, ?int $userId = null): PickList
    {
        if (! in_array($trip->status, [TripStatus::Draft, TripStatus::Ready], true)) {
            throw new StockException(__('Yığım yalnız qaralama və ya hazır reys üçün yaradıla bilər.'), 'trip_state');
        }
        if ($trip->warehouse_id === null) {
            throw new StockException(__('Reysin anbarı yoxdur.'), 'no_warehouse');
        }
        if (PickList::query()->where('trip_id', $trip->id)->whereNot('status', 'cancelled')->exists()) {
            throw new StockException(__('Bu reys üçün yığım vərəqi artıq var.'), 'exists');
        }

        return DB::transaction(function () use ($trip, $userId) {
            $staging = $this->stock->systemLocation($trip->warehouse_id, 'staging');
            $list = new PickList(['warehouse_id' => $trip->warehouse_id, 'trip_id' => $trip->id, 'staging_location_id' => $staging->id, 'created_by' => $userId]);
            $list->number = 'PK-'.$trip->number;
            $list->save();

            $orders = $trip->orders()->with(['lines.item', 'tripStop'])->where('status', OrderStatus::Planned->value)->get()
                ->sortBy(fn (Order $o) => [$o->tripStop?->sequence ?? 0, $o->id]);

            foreach ($orders as $order) {
                foreach ($order->lines as $line) {
                    if ($line->item_id === null) {
                        continue; // free-text line without a catalog item: nothing to pick
                    }
                    $this->allocateLine($list, $line, $line->baseQuantity());
                }
                $this->orders->transition($order, OrderStatus::Picking, ['note' => $list->number, 'user_id' => $userId]);
            }

            $this->resequence($list);

            return $list;
        });
    }

    /**
     * Confirm a pick. $qty below the task quantity is a short pick: the
     * remainder is released and the order line keeps the shortage.
     */
    public function confirmPick(WarehouseTask $task, float $qty, ?int $userId, ?string $clientUuid = null): WarehouseTask
    {
        if (! $task->isOpen()) {
            return $task; // idempotent re-submit
        }
        $remaining = round($task->quantity - $task->done_qty, 3);
        if ($qty < 0 || $qty > $remaining + 1e-9) {
            throw new StockException(__('Miqdar 0 ilə :q arasında olmalıdır.', ['q' => $remaining]), 'invalid_qty');
        }
        if ($task->from_location_id === null) {
            throw new StockException(__('Bu tapşırıq üçün stok tapılmayıb (çatışmazlıq).'), 'no_stock');
        }
        $task->loadMissing(['item', 'lot', 'fromLocation', 'pickList.staging', 'orderLine']);

        return DB::transaction(function () use ($task, $qty, $remaining, $userId, $clientUuid) {
            $list = $task->pickList;

            if ($qty > 0) {
                $this->stock->move($task->item, $task->fromLocation, $list->staging, $qty, $task->lot, 'pick', $task, [
                    'user_id' => $userId, 'consume_reserved' => true, 'reserve_at_target' => true,
                ]);
            }
            $short = round($remaining - $qty, 3);
            if ($short > 0) {
                $this->stock->release($task->from_location_id, $task->item_id, $task->lot_id, $short);
            }

            $task->forceFill([
                'done_qty' => round($task->done_qty + $qty, 3),
                'status' => $short > 0 ? 'short' : 'done',
                'completed_by' => $userId,
                'completed_at' => now(),
                'client_uuid' => $clientUuid,
            ])->save();

            if ($task->orderLine) {
                $line = $task->orderLine;
                $line->forceFill(['picked_qty' => round(($line->picked_qty ?? 0) + $qty / ($line->unit_factor ?: 1), 3)])->save();
            }

            if ($list->status === 'open') {
                $list->forceFill(['status' => 'in_progress', 'assigned_to' => $list->assigned_to ?? $userId])->save();
            }
            $this->settle($list->fresh(), $userId);

            return $task;
        });
    }

    /** Load one order onto the vehicle (scan at the dock): stock leaves the warehouse. */
    public function loadOrder(PickList $list, Order $order, ?int $userId = null): Order
    {
        if ($order->trip_id !== $list->trip_id) {
            throw new StockException(__('Sifariş ":n" bu reysə aid deyil.', ['n' => $order->number]), 'wrong_trip');
        }
        if ($order->status === OrderStatus::Loaded) {
            return $order;
        }
        if ($order->status !== OrderStatus::Picked) {
            throw new StockException(__('Sifariş ":n" hələ yığılmayıb.', ['n' => $order->number]), 'not_picked');
        }

        $list->loadMissing('staging');

        return DB::transaction(function () use ($list, $order, $userId) {
            $tasks = WarehouseTask::query()->with(['item', 'lot'])->where('pick_list_id', $list->id)
                ->whereIn('order_line_id', $order->lines()->pluck('id'))->where('done_qty', '>', 0)->get();

            foreach ($tasks as $task) {
                $this->stock->remove($task->item, $list->staging, $task->done_qty, $task->lot, 'ship', $order, [
                    'user_id' => $userId, 'consume_reserved' => true,
                ]);
            }

            $this->orders->transition($order, OrderStatus::Loaded, ['note' => $list->number, 'user_id' => $userId]);
            Package::query()->where('order_id', $order->id)->whereNull('loaded_at')->update(['loaded_at' => now(), 'loaded_by' => $userId]);

            $pending = Order::query()->where('trip_id', $list->trip_id)->where('status', OrderStatus::Picked->value)->exists();
            if (! $pending && $list->status === 'picked') {
                $list->forceFill(['status' => 'loaded', 'loaded_at' => now()])->save();
            }

            return $order->fresh();
        });
    }

    /** Load every picked order of the list. */
    public function loadAll(PickList $list, ?int $userId = null): int
    {
        $orders = Order::query()->where('trip_id', $list->trip_id)->where('status', OrderStatus::Picked->value)->orderBy('id')->get();
        foreach ($orders as $order) {
            $this->loadOrder($list, $order, $userId);
        }

        return $orders->count();
    }

    /**
     * An order left the trip (or was cancelled) while being picked: release
     * reservations and return already picked goods from staging to the bin.
     */
    public function releaseOrder(Order $order): void
    {
        $tasks = WarehouseTask::query()->with(['item', 'lot', 'pickList', 'fromLocation'])->where('type', 'pick')
            ->whereIn('order_line_id', OrderLine::query()->where('order_id', $order->id)->pluck('id'))->get();

        DB::transaction(function () use ($tasks) {
            foreach ($tasks as $task) {
                if ($task->isOpen()) {
                    $remaining = round($task->quantity - $task->done_qty, 3);
                    if ($task->from_location_id && $remaining > 0) {
                        $this->stock->release($task->from_location_id, $task->item_id, $task->lot_id, $remaining);
                    }
                    $task->forceFill(['status' => 'cancelled'])->save();
                }

                if ($task->done_qty > 0 && $task->pickList?->staging_location_id && $task->pickList->status !== 'loaded') {
                    $this->stock->release($task->pickList->staging_location_id, $task->item_id, $task->lot_id, $task->done_qty);
                    WarehouseTask::query()->create([
                        'warehouse_id' => $task->warehouse_id,
                        'type' => 'move',
                        'item_id' => $task->item_id,
                        'lot_id' => $task->lot_id,
                        'from_location_id' => $task->pickList->staging_location_id,
                        'to_location_id' => $task->from_location_id,
                        'quantity' => $task->done_qty,
                    ]);
                }
            }
        });
    }

    public function cancel(PickList $list, ?int $userId = null): void
    {
        DB::transaction(function () use ($list, $userId) {
            // The OrderStatusChanged listener releases reservations and stages returns.
            foreach (Order::query()->where('trip_id', $list->trip_id)->whereIn('status', [OrderStatus::Picking->value, OrderStatus::Picked->value])->get() as $order) {
                $this->orders->transition($order, OrderStatus::Planned, ['note' => 'pick list cancelled', 'user_id' => $userId]);
            }
            $list->forceFill(['status' => 'cancelled'])->save();
        });
    }

    // ------------------------------------------------------------------

    /** FEFO allocation across pickable bins; unallocated quantity becomes a "short" task. */
    private function allocateLine(PickList $list, OrderLine $line, float $needed): void
    {
        $levels = StockLevel::query()
            ->select('stock_levels.*')
            ->join('locations', 'locations.id', '=', 'stock_levels.location_id')
            ->leftJoin('lots', 'lots.id', '=', 'stock_levels.lot_id')
            ->where('stock_levels.warehouse_id', $list->warehouse_id)
            ->where('stock_levels.item_id', $line->item_id)
            ->where('stock_levels.status', 'available')
            ->whereColumn('stock_levels.quantity', '>', 'stock_levels.reserved_qty')
            ->where('locations.is_active', true)
            ->where('locations.is_pickable', true)
            ->whereIn('locations.type', ['pick', 'storage'])
            ->where(fn ($q) => $q->whereNull('lots.expiry_date')->orWhere('lots.expiry_date', '>=', today()->toDateString()))
            ->orderByRaw('CASE WHEN lots.expiry_date IS NULL THEN 1 ELSE 0 END')
            ->orderBy('lots.expiry_date')
            ->orderByRaw("CASE WHEN locations.type = 'pick' THEN 0 ELSE 1 END")
            ->orderBy('locations.walk_sequence')
            ->orderBy('stock_levels.id')
            ->get();

        foreach ($levels as $level) {
            if ($needed <= 1e-9) {
                break;
            }
            $take = min($needed, $level->freeQty());
            if ($take <= 0) {
                continue;
            }
            $this->stock->reserve($level, $take);
            $this->task($list, $line, $take, $level->location_id, $level->lot_id);
            $needed = round($needed - $take, 3);
        }

        if ($needed > 1e-9) {
            $this->task($list, $line, $needed, null, null, 'short');
        }
    }

    private function task(PickList $list, OrderLine $line, float $qty, ?int $locationId, ?int $lotId, string $status = 'open'): WarehouseTask
    {
        return WarehouseTask::query()->create([
            'warehouse_id' => $list->warehouse_id,
            'type' => 'pick',
            'status' => $status,
            'item_id' => $line->item_id,
            'lot_id' => $lotId,
            'from_location_id' => $locationId,
            'to_location_id' => $list->staging_location_id,
            'quantity' => round($qty, 3),
            'pick_list_id' => $list->id,
            'order_line_id' => $line->id,
        ]);
    }

    /** Order tasks along the warehouse walk path (S-shape by walk_sequence). */
    private function resequence(PickList $list): void
    {
        $tasks = WarehouseTask::query()->where('pick_list_id', $list->id)->with('fromLocation')->get()
            ->sortBy(fn (WarehouseTask $t) => [$t->fromLocation?->walk_sequence ?? PHP_INT_MAX, $t->fromLocation?->code ?? 'zzz', $t->item_id, $t->id])
            ->values();

        foreach ($tasks as $i => $task) {
            $task->forceFill(['sequence' => $i + 1])->save();
        }
    }

    /** When all tasks of an order are finished the order is picked; same for the list. */
    private function settle(PickList $list, ?int $userId): void
    {
        $tasks = WarehouseTask::query()->where('pick_list_id', $list->id)->with('orderLine')->get();
        $byOrder = $tasks->groupBy(fn (WarehouseTask $t) => $t->orderLine?->order_id);

        foreach ($byOrder as $orderId => $orderTasks) {
            if (! $orderId || $orderTasks->contains(fn (WarehouseTask $t) => $t->isOpen())) {
                continue;
            }
            $order = Order::query()->find($orderId);
            if ($order && $order->status === OrderStatus::Picking) {
                $this->orders->transition($order, OrderStatus::Picked, ['note' => $list->number, 'user_id' => $userId]);
            }
        }

        if (! $tasks->contains(fn (WarehouseTask $t) => $t->isOpen()) && in_array($list->status, ['open', 'in_progress'], true)) {
            $list->forceFill(['status' => 'picked', 'picked_at' => now()])->save();
        }
    }

    /** @return Collection<int, array{location: ?Location, item: mixed, qty: float, tasks: Collection}> tasks grouped per bin+item for batch picking */
    public function batchView(PickList $list): Collection
    {
        return $list->tasks()->with(['fromLocation', 'item', 'lot', 'orderLine.order.tripStop'])->get()
            ->groupBy(fn (WarehouseTask $t) => ($t->from_location_id ?? 0).'-'.$t->item_id.'-'.($t->lot_id ?? 0))
            ->map(fn (Collection $group) => [
                'location' => $group->first()->fromLocation,
                'item' => $group->first()->item,
                'lot' => $group->first()->lot,
                'qty' => round($group->sum('quantity'), 3),
                'done' => round($group->sum('done_qty'), 3),
                'tasks' => $group,
            ])->values();
    }
}
