<?php

namespace App\Services\Wms;

use App\Enums\OrderStatus;
use App\Models\Order;
use App\Models\OrderLine;
use App\Models\Trip;
use App\Models\Wms\Location;
use App\Models\Wms\PickList;
use App\Models\Wms\Receipt;
use App\Models\Wms\StockMovement;
use App\Models\Wms\WarehouseTask;
use App\Support\Modules;
use App\Support\Tenancy\CurrentTenant;

/**
 * Goods that come back on the vehicle: what was shipped from the warehouse but
 * not delivered, and returns collected from customers. They are not booked
 * straight into stock; an expected receipt is prepared so the warehouse counts
 * them in (good / damaged) like any other inbound.
 */
class ReturnsService
{
    public const SOURCE = 'trip_return';

    public function __construct(private ReceivingService $receiving, private CurrentTenant $current)
    {
    }

    /** Prepare the return receipt of a finished trip; null when nothing comes back. */
    public function receiveFromTrip(Trip $trip): ?Receipt
    {
        if (! $this->usesWarehouse($trip->warehouse_id)) {
            return null;
        }

        $orders = $trip->orders()->with(['lines.item'])->get();
        foreach ($orders as $order) {
            $this->markReturnedQuantities($order);
        }

        $lines = [];
        foreach (PickList::query()->where('trip_id', $trip->id)->whereNot('status', 'cancelled')->get() as $list) {
            $lines = [...$lines, ...$this->undelivered($list, $trip)];
        }
        foreach ($orders->filter(fn (Order $o) => $o->type->isCollected() && in_array($o->status, [OrderStatus::Delivered, OrderStatus::PartiallyDelivered], true)) as $order) {
            foreach ($order->lines as $line) {
                $qty = round((float) $line->delivered_qty * ($line->unit_factor ?: 1), 3);
                if ($line->item_id !== null && $qty > 0) {
                    $lines[] = ['item_id' => $line->item_id, 'lot_no' => $line->lot_no, 'expiry_date' => null, 'expected_qty' => $qty];
                }
            }
        }

        return $this->receipt($trip->warehouse_id, $trip->number, __('Reysdən qaytarma: :n', ['n' => $trip->number]), $lines);
    }

    /** An order taken off a vehicle after loading: its goods are back at the dock. */
    public function receiveUnloaded(Order $order): ?Receipt
    {
        $task = $this->shippedTasks(fn ($q) => $q->whereIn('order_line_id', $order->lines()->pluck('id')))->last();
        $list = $task?->pickList;
        if ($list === null) {
            return null;
        }

        $lines = $this->shippedTasks(fn ($q) => $q->where('pick_list_id', $list->id)->whereIn('order_line_id', $order->lines()->pluck('id')))
            ->map(fn (WarehouseTask $t) => $this->line($t, $t->done_qty))->all();

        return $this->receipt($list->warehouse_id, $list->number.'/'.$order->number, __('Yüklənmiş sifariş çıxarıldı: :n', ['n' => $order->number]), $lines);
    }

    // ------------------------------------------------------------------

    /** @return list<array{item_id: int, lot_no: string|null, expiry_date: string|null, expected_qty: float}> */
    private function undelivered(PickList $list, Trip $trip): array
    {
        $tasks = $this->shippedTasks(fn ($q) => $q->where('pick_list_id', $list->id));
        $result = [];

        foreach ($tasks->groupBy('order_line_id') as $lineTasks) {
            /** @var OrderLine $line */
            $line = $lineTasks->first()->orderLine;
            $order = $line->order;
            // Re-planned onto another trip meanwhile: nothing of it was handed over on this one.
            $delivered = $order?->trip_id === $trip->id && in_array($order->status, [OrderStatus::Delivered, OrderStatus::PartiallyDelivered], true)
                ? (float) $line->delivered_qty * ($line->unit_factor ?: 1)
                : 0.0;

            foreach ($lineTasks as $task) {
                $handed = min($delivered, $task->done_qty);
                $delivered -= $handed;
                if (($left = round($task->done_qty - $handed, 3)) > 0) {
                    $result[] = $this->line($task, $left);
                }
            }
        }

        return $result;
    }

    /** Pick tasks whose goods really left the warehouse (scanned onto the vehicle). */
    private function shippedTasks(callable $scope)
    {
        $tasks = WarehouseTask::query()->with(['pickList', 'lot', 'orderLine.order'])->where('type', 'pick')->where('done_qty', '>', 0)
            ->whereNotNull('order_line_id')->tap($scope)->orderBy('id')->get()->filter(fn (WarehouseTask $t) => $t->orderLine !== null);
        $shipped = StockMovement::query()->where('type', 'ship')->where('reference_type', (new Order)->getMorphClass())
            ->whereIn('reference_id', $tasks->map(fn (WarehouseTask $t) => $t->orderLine->order_id)->unique())
            ->get(['reference_id', 'created_at'])->groupBy('reference_id');

        return $tasks->filter(fn (WarehouseTask $t) => $shipped->get($t->orderLine->order_id)
            ?->contains(fn (StockMovement $m) => $m->created_at->gte($t->pickList->created_at)) ?? false)->values();
    }

    private function line(WarehouseTask $task, float $qty): array
    {
        return ['item_id' => $task->item_id, 'lot_no' => $task->lot?->lot_no, 'expiry_date' => $task->lot?->expiry_date?->toDateString(), 'expected_qty' => $qty];
    }

    private function receipt(int $warehouseId, string $reference, string $title, array $lines): ?Receipt
    {
        $merged = [];
        foreach ($lines as $line) {
            $key = $line['item_id'].'|'.$line['lot_no'];
            $merged[$key] ??= ['expected_qty' => 0.0] + $line;
            $merged[$key]['expected_qty'] = round($merged[$key]['expected_qty'] + $line['expected_qty'], 3);
        }
        if ($merged === [] || Receipt::query()->where('source', self::SOURCE)->where('external_id', $reference)->exists()) {
            return null;
        }

        return $this->receiving->create([
            'warehouse_id' => $warehouseId,
            'supplier_name' => mb_substr($title, 0, 200),
            'supplier_document' => mb_substr($reference, 0, 60),
            'external_id' => $reference,
            'source' => self::SOURCE,
            'expected_at' => today()->toDateString(),
            'lines' => array_values($merged),
        ], auth()->id());
    }

    private function markReturnedQuantities(Order $order): void
    {
        if ($order->type->isCollected() || ! in_array($order->status, [OrderStatus::PartiallyDelivered, OrderStatus::Failed], true)) {
            return;
        }
        foreach ($order->lines as $line) {
            $line->update(['returned_qty' => round($line->quantity - (float) $line->delivered_qty, 3)]);
        }
    }

    private function usesWarehouse(?int $warehouseId): bool
    {
        return $warehouseId !== null
            && $this->current->getOrFail()->hasModule(Modules::WMS)
            && Location::query()->where('warehouse_id', $warehouseId)->exists();
    }
}
