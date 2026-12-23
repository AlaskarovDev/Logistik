<?php

namespace App\Listeners;

use App\Enums\OrderStatus;
use App\Events\OrderStatusChanged;
use App\Models\Wms\Package;
use App\Services\Wms\PickingService;
use App\Services\Wms\ReturnsService;

/** An order leaving picking (back to planning, removed, cancelled) gives its stock back. */
class ReleaseWarehouseAllocation
{
    public function __construct(private PickingService $picking, private ReturnsService $returns)
    {
    }

    public function handle(OrderStatusChanged $event): void
    {
        $wasInWarehouse = in_array($event->from, [OrderStatus::Picking, OrderStatus::Picked], true);
        $leftWarehouse = in_array($event->to, [OrderStatus::New, OrderStatus::Planned, OrderStatus::Cancelled], true);

        if ($wasInWarehouse && $leftWarehouse) {
            $this->picking->releaseOrder($event->order);
        }
        // The boxes are opened again: their labels must not be scanned on another trip.
        if ($leftWarehouse && $event->from !== OrderStatus::New) {
            Package::query()->where('order_id', $event->order->id)->delete();
        }
        // Already on the vehicle: the stock was shipped, so it has to be received again.
        if ($event->from === OrderStatus::Loaded && $leftWarehouse) {
            $this->returns->receiveUnloaded($event->order);
        }
    }
}
