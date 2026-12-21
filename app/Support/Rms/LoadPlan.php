<?php

namespace App\Support\Rms;

use App\Enums\OrderStatus;
use App\Enums\VehicleType;
use App\Models\Order;
use App\Models\Trip;

/**
 * Visual load plan of a trip: the cargo space is split into pallet slots and
 * the trip's orders are placed LIFO (the last stop's goods go in first, at the
 * front; the first stop's goods end up at the door). Nothing is stored: the
 * plan is derived from the vehicle's capacity, the stop sequence and the
 * orders' weight/volume, and the slot state from the orders' WMS status.
 */
class LoadPlan
{
    /** Pallet places assumed when the vehicle does not say. */
    public const DEFAULT_PALLETS = [
        'car' => 2,
        'motorcycle' => 1,
        'van' => 6,
        'truck' => 12,
        'refrigerated' => 12,
    ];

    /**
     * @return array{
     *     rows: int, cols: int, pallets: int,
     *     slots: list<array{id: string, row: int, col: int, state: string, order: ?string, stop: ?int}>,
     *     orders: list<array{id: int, number: string, customer: ?string, stop: ?int, kg: float, state: string, slots: list<string>, is_return: bool}>,
     *     overflow: list<string>, used: int, fill: int, weight_kg: float, capacity_kg: float, overweight: bool,
     *     sections: list<array{key: string, used: int, total: int, pct: int}>
     * }
     */
    public static function build(Trip $trip): array
    {
        $trip->loadMissing(['vehicle', 'stops.orders.customer']);
        $vehicle = $trip->vehicle;

        $type = $vehicle?->type instanceof VehicleType ? $vehicle->type->value : (string) ($vehicle?->type ?? 'van');
        $pallets = max(1, (int) ($vehicle?->capacity_pallets ?: (self::DEFAULT_PALLETS[$type] ?? 8)));
        $rows = $pallets >= 12 ? 3 : ($pallets >= 4 ? 2 : 1);
        $cols = (int) ceil($pallets / $rows);
        $pallets = $rows * $cols;

        $capacityKg = (float) ($vehicle?->capacity_kg ?? 0);
        $capacityM3 = (float) ($vehicle?->capacity_m3 ?? 0);
        $perSlotKg = $capacityKg > 0 ? $capacityKg / $pallets : 0;
        $perSlotM3 = $capacityM3 > 0 ? $capacityM3 / $pallets : 0;

        // Slots fill from the front (column 1) row by row, so one stop's goods stay together.
        $order = [];
        for ($c = 1; $c <= $cols; $c++) {
            for ($r = 0; $r < $rows; $r++) {
                $order[] = chr(65 + $r).$c;
            }
        }
        $slots = [];
        foreach ($order as $i => $id) {
            $slots[$id] = ['id' => $id, 'row' => (int) ($i % $rows), 'col' => (int) intdiv($i, $rows) + 1, 'state' => 'free', 'order' => null, 'stop' => null];
        }

        $orders = [];
        $overflow = [];
        $cursor = 0;
        $weight = 0.0;
        foreach ($trip->stops->sortByDesc('sequence') as $stop) {
            foreach ($stop->orders->sortBy('id') as $o) {
                /** @var Order $o */
                $state = self::state($o->status);
                $need = 1;
                if ($perSlotKg > 0) {
                    $need = max($need, (int) ceil(($o->total_weight_kg ?: 0) / $perSlotKg - 0.0001));
                }
                if ($perSlotM3 > 0) {
                    $need = max($need, (int) ceil(($o->total_volume_m3 ?: 0) / $perSlotM3 - 0.0001));
                }
                $taken = [];
                for ($k = 0; $k < $need && $cursor < count($order); $k++, $cursor++) {
                    $id = $order[$cursor];
                    $slots[$id] = array_merge($slots[$id], ['state' => $state, 'order' => $o->number, 'stop' => $stop->sequence]);
                    $taken[] = $id;
                }
                if (count($taken) < $need) {
                    $overflow[] = $o->number;
                }
                if ($state !== 'gone') {
                    $weight += (float) $o->total_weight_kg;
                }
                $orders[] = [
                    'id' => $o->id,
                    'number' => $o->number,
                    'customer' => $o->customer?->name,
                    'stop' => $stop->sequence,
                    'kg' => (float) $o->total_weight_kg,
                    'state' => $state,
                    'slots' => $taken,
                    'is_return' => ($o->type?->value ?? null) === 'return',
                ];
            }
        }

        $used = collect($slots)->filter(fn ($s) => ! in_array($s['state'], ['free', 'gone'], true))->count();
        $third = max(1, (int) ceil($cols / 3));
        $sections = [];
        foreach (['front' => [1, $third], 'middle' => [$third + 1, $cols - $third], 'back' => [$cols - $third + 1, $cols]] as $key => [$from, $to]) {
            $in = collect($slots)->filter(fn ($s) => $s['col'] >= $from && $s['col'] <= $to);
            $total = $in->count();
            $busy = $in->filter(fn ($s) => ! in_array($s['state'], ['free', 'gone'], true))->count();
            $sections[] = ['key' => $key, 'used' => $busy, 'total' => $total, 'pct' => $total ? (int) round($busy / $total * 100) : 0];
        }

        return [
            'rows' => $rows,
            'cols' => $cols,
            'pallets' => $pallets,
            'slots' => array_values($slots),
            'orders' => $orders,
            'overflow' => $overflow,
            'used' => $used,
            'fill' => (int) round($used / $pallets * 100),
            'weight_kg' => round($weight, 1),
            'capacity_kg' => $capacityKg,
            'overweight' => $capacityKg > 0 && $weight > $capacityKg,
            'sections' => $sections,
        ];
    }

    /** loaded = on the vehicle; picked = waiting at the dock; planned = not picked yet; gone = already delivered/returned. */
    public static function state(?OrderStatus $status): string
    {
        return match ($status) {
            OrderStatus::Loaded, OrderStatus::InTransit => 'loaded',
            OrderStatus::Picked => 'picked',
            OrderStatus::Delivered, OrderStatus::PartiallyDelivered, OrderStatus::Failed, OrderStatus::Returned, OrderStatus::Cancelled => 'gone',
            default => 'planned',
        };
    }
}
