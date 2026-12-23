<?php

namespace App\Services\Costs;

use App\Models\Order;
use App\Models\Tariff;
use Illuminate\Support\Carbon;

class TariffService
{
    /** Set the delivery fee from the tariffs unless a person or the ERP fixed it. Does not save. */
    public function apply(Order $order): void
    {
        if ($order->delivery_fee_manual) {
            return;
        }
        $tariff = $this->find($order);
        $order->tariff_id = $tariff?->id;
        $order->delivery_fee = $tariff?->fee($order);
    }

    /** Customer beats zone, zone beats region, region beats the general tariff; then the newest. */
    public function find(Order $order): ?Tariff
    {
        $date = Carbon::parse($order->delivery_date ?? $order->order_date ?? today())->toDateString();
        $matches = fn (string $column) => fn ($q) => $q->whereNull($column)->orWhere($column, $order->{$column});

        return Tariff::query()->where('is_active', true)
            ->where($matches('customer_id'))->where($matches('zone_id'))->where($matches('region_id'))
            ->where(fn ($q) => $q->whereNull('valid_from')->orWhereDate('valid_from', '<=', $date))
            ->where(fn ($q) => $q->whereNull('valid_until')->orWhereDate('valid_until', '>=', $date))
            ->get()
            ->sortByDesc(fn (Tariff $t) => [$t->customer_id ? 1 : 0, $t->zone_id ? 1 : 0, $t->region_id ? 1 : 0, $t->id])
            ->first();
    }

    /** Re-price orders that have not left the warehouse yet. */
    public function reapplyToOpenOrders(): int
    {
        $changed = 0;
        Order::query()->whereIn('status', ['new', 'planned', 'picking', 'picked', 'loaded', 'failed'])->where('delivery_fee_manual', false)
            ->chunkById(500, function ($orders) use (&$changed) {
                foreach ($orders as $order) {
                    $this->apply($order);
                    if ($order->isDirty(['delivery_fee', 'tariff_id'])) {
                        $order->save();
                        $changed++;
                    }
                }
            });

        return $changed;
    }
}
