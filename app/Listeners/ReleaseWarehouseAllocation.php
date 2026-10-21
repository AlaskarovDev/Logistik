<?php

namespace App\Listeners;

use App\Enums\OrderStatus;
use App\Events\OrderStatusChanged;
use App\Services\Wms\PickingService;

/** An order leaving picking (back to planning, removed, cancelled) gives its stock back. */
class ReleaseWarehouseAllocation
{
    public function __construct(private PickingService $picking)
    {
    }

    public function handle(OrderStatusChanged $event): void
    {
        $wasInWarehouse = in_array($event->from, [OrderStatus::Picking, OrderStatus::Picked], true);
        $leftWarehouse = in_array($event->to, [OrderStatus::New, OrderStatus::Planned, OrderStatus::Cancelled], true);

        if ($wasInWarehouse && $leftWarehouse) {
            $this->picking->releaseOrder($event->order);
        }
    }
}
