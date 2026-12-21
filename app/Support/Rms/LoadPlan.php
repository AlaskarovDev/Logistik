<?php

namespace App\Support\Rms;

use App\Enums\OrderStatus;
use App\Enums\VehicleType;
use App\Models\Order;
use App\Models\Trip;
use App\Models\Vehicle;
use App\Models\VehicleModel;

/**
 * Visual load plan of a trip: the cargo space is split into pallet slots and
 * the trip's orders are placed LIFO (the last stop's goods go in first, at the
 * front; the first stop's goods end up at the door). Nothing is stored: the
 * plan is derived from the vehicle's capacity, the stop sequence and the
 * orders' weight/volume, and the slot state from the orders' WMS status.
 *
 * Mode "balanced" keeps the LIFO order but centres the occupied block between
 * the axles, which takes weight off the front axle of a partly loaded vehicle.
 * Axle loads are an estimate (rigid truck, or tractor + semi-trailer for big
 * trucks; assumed tare), shown to
 * warn about an unbalanced load, not a certified weighing.
 */
class LoadPlan
{
    public const MODE_LIFO = 'lifo';

    public const MODE_BALANCED = 'balanced';

    /** Pallet places assumed when the vehicle does not say. */
    public const DEFAULT_PALLETS = [
        'car' => 2,
        'motorcycle' => 1,
        'van' => 6,
        'truck' => 12,
        'refrigerated' => 12,
    ];

    /** Cargo body position relative to the axles: 0 = front axle, 1 = rear axle. */
    private const BODY_START = 0.18;

    private const BODY_END = 1.22;

    /** Trucks with at least this many pallet places are a tractor with a semi-trailer. */
    public const SEMI_PALLETS = 18;

    /** Below this many pallet places a van/car is shown as the small box truck. */
    public const RIGID_PALLETS = 10;

    /**
     * Built-in side images (public/images/vehicles) and where their cargo space and
     * axles are, in % of the image: box = [left, top, width, height], axles = key => x.
     * A company's own model photo (VehicleModel) replaces these.
     */
    public const ART = [
        'semi' => ['image' => 'images/vehicles/semi.webp', 'ratio' => 3.412,
            'box' => [22.0, 11.7, 74.6, 52.0], 'axles' => ['front' => 9.9, 'drive' => 33.7, 'trailer' => 74.9]],
        'rigid' => ['image' => 'images/vehicles/rigid.webp', 'ratio' => 2.546,
            'box' => [23.3, 5.3, 73.7, 61.1], 'axles' => ['front' => 12.8, 'rear' => 70.5]],
        'small' => ['image' => 'images/vehicles/small.webp', 'ratio' => 2.293,
            'box' => [24.2, 5.4, 71.3, 60.6], 'axles' => ['front' => 17.1, 'rear' => 71.3]],
        'reefer' => ['image' => 'images/vehicles/reefer.webp', 'ratio' => 3.276,
            'box' => [23.4, 10.2, 75.2, 57.6], 'axles' => ['front' => 9.9, 'drive' => 34.9, 'trailer' => 74.7]],
        'medium' => ['image' => 'images/vehicles/medium.webp', 'ratio' => 2.287,
            'box' => [23.5, 5.7, 72.4, 59.4], 'axles' => ['front' => 15.9, 'rear' => 71.2]],
        'van' => ['image' => 'images/vehicles/van.webp', 'ratio' => 2.203,
            'box' => [37.5, 5.4, 58.5, 63.9], 'axles' => ['front' => 14.4, 'rear' => 75.0]],
    ];

    /** Built-in image kinds, with their label for the vehicle model form. */
    public const KINDS = ['semi', 'reefer', 'rigid', 'medium', 'small', 'van'];

    public static function kindLabels(): array
    {
        return [
            'semi' => __('Dartqı + tent qoşqu'),
            'reefer' => __('Dartqı + soyuducu qoşqu'),
            'rigid' => __('Böyük yük maşını (3 ox)'),
            'medium' => __('Orta yük maşını'),
            'small' => __('Kiçik yük maşını'),
            'van' => __('Furqon (kuzovlu)'),
        ];
    }

    /** Kinds drawn as a tractor with a semi-trailer (three axle groups). */
    public static function isSemi(string $kind): bool
    {
        return in_array($kind, ['semi', 'reefer'], true);
    }

    /** Warm tones per stop (same stop = same colour), as on the loading sheet. */
    public const STOP_COLORS = ['#f5e6c8', '#e9c9a0', '#d9a877', '#efd9b4', '#d8b48a', '#c99a6b', '#f1dfc2', '#e2bf94'];

    /**
     * @return array<string, mixed>
     */
    public static function build(Trip $trip, string $mode = self::MODE_LIFO, ?string $kind = null): array
    {
        $trip->loadMissing(['vehicle', 'stops.orders.customer']);
        $vehicle = $trip->vehicle;

        $type = self::typeOf($vehicle);
        [$rows, $cols] = self::grid($vehicle);
        $pallets = $rows * $cols;
        $kind = in_array($kind, self::KINDS, true) ? $kind : self::kindOf($type, $pallets);

        $capacityKg = (float) ($vehicle?->capacity_kg ?? 0);
        $capacityM3 = (float) ($vehicle?->capacity_m3 ?? 0);
        $perSlotKg = $capacityKg > 0 ? $capacityKg / $pallets : 0;
        $perSlotM3 = $capacityM3 > 0 ? $capacityM3 / $pallets : 0;

        // Orders in loading order (last stop first) with the places each needs.
        $queue = [];
        $stopIndex = [];
        foreach ($trip->stops->sortByDesc('sequence') as $stop) {
            $stopIndex[$stop->sequence] ??= count($stopIndex);
            foreach ($stop->orders->sortBy('id') as $o) {
                /** @var Order $o */
                $need = 1;
                if ($perSlotKg > 0) {
                    $need = max($need, (int) ceil(($o->total_weight_kg ?: 0) / $perSlotKg - 0.0001));
                }
                if ($perSlotM3 > 0) {
                    $need = max($need, (int) ceil(($o->total_volume_m3 ?: 0) / $perSlotM3 - 0.0001));
                }
                $queue[] = [$stop, $o, $need];
            }
        }

        // Slots fill from the front (column 1) row by row, so one stop's goods stay together.
        $order = [];
        for ($c = 1; $c <= $cols; $c++) {
            for ($r = 0; $r < $rows; $r++) {
                $order[] = chr(65 + $r).$c;
            }
        }
        $slots = [];
        foreach ($order as $i => $id) {
            $slots[$id] = ['id' => $id, 'row' => (int) ($i % $rows), 'col' => (int) intdiv($i, $rows) + 1, 'state' => 'free',
                'order' => null, 'stop' => null, 'customer' => null, 'kg' => 0.0, 'm3' => 0.0, 'color' => null];
        }

        // Balanced: start the block so the free columns are split around it, leaning towards the rear axle.
        $shift = 0;
        if ($mode === self::MODE_BALANCED) {
            $needed = collect($queue)->reject(fn ($q) => self::state($q[1]->status) === 'gone')->sum(fn ($q) => $q[2]);
            $usedCols = (int) ceil(min($pallets, $needed) / $rows);
            $shift = (int) round(($cols - $usedCols) / 2);
        }
        $cursor = $shift * $rows;

        $orders = [];
        $overflow = [];
        $weight = 0.0;
        $volume = 0.0;
        foreach ($queue as [$stop, $o, $need]) {
            $state = self::state($o->status);
            $color = self::STOP_COLORS[$stopIndex[$stop->sequence] % count(self::STOP_COLORS)];
            $taken = [];
            // Delivered/returned goods are off the vehicle: they take no place.
            for ($k = 0; $state !== 'gone' && $k < $need && $cursor < count($order); $k++, $cursor++) {
                $taken[] = $order[$cursor];
            }
            foreach ($taken as $id) {
                $slots[$id] = array_merge($slots[$id], [
                    'state' => $state, 'order' => $o->number, 'stop' => $stop->sequence, 'customer' => $o->customer?->name,
                    'kg' => round((float) $o->total_weight_kg / count($taken), 1),
                    'm3' => round((float) $o->total_volume_m3 / count($taken), 3),
                    'color' => $color,
                ]);
            }
            if ($state !== 'gone' && count($taken) < $need) {
                $overflow[] = $o->number;
            }
            if ($state !== 'gone') {
                $weight += (float) $o->total_weight_kg;
                $volume += (float) $o->total_volume_m3;
            }
            $orders[] = [
                'id' => $o->id,
                'number' => $o->number,
                'customer' => $o->customer?->name,
                'stop' => $stop->sequence,
                'kg' => (float) $o->total_weight_kg,
                'm3' => (float) $o->total_volume_m3,
                'pallets' => $need,
                'state' => $state,
                'slots' => $taken,
                'color' => $color,
                'is_return' => ($o->type?->value ?? null) === 'return',
            ];
        }

        $busy = fn (array $s) => ! in_array($s['state'], ['free', 'gone'], true);
        $used = collect($slots)->filter($busy)->count();
        $third = max(1, (int) ceil($cols / 3));
        $sections = [];
        foreach (['front' => [1, $third], 'middle' => [$third + 1, $cols - $third], 'back' => [$cols - $third + 1, $cols]] as $key => [$from, $to]) {
            $in = collect($slots)->filter(fn ($s) => $s['col'] >= $from && $s['col'] <= $to);
            $total = $in->count();
            $n = $in->filter($busy)->count();
            $sections[] = ['key' => $key, 'used' => $n, 'total' => $total, 'pct' => $total ? (int) round($n / $total * 100) : 0];
        }

        // Side view: one stack per column, bottom row first.
        $columns = [];
        for ($c = 1; $c <= $cols; $c++) {
            $columns[] = ['col' => $c, 'stack' => collect($slots)->where('col', $c)->sortBy('row')->values()->all()];
        }

        return [
            'mode' => $mode,
            'shift' => $shift,
            'kind' => $kind,
            'art' => self::ART[$kind],
            'rows' => $rows,
            'cols' => $cols,
            'pallets' => $pallets,
            'slots' => array_values($slots),
            'columns' => $columns,
            'orders' => $orders,
            'overflow' => $overflow,
            'used' => $used,
            'fill' => (int) round($used / $pallets * 100),
            'weight_kg' => round($weight, 1),
            'capacity_kg' => $capacityKg,
            'volume_m3' => round($volume, 2),
            'capacity_m3' => $capacityM3,
            'overweight' => $capacityKg > 0 && $weight > $capacityKg,
            'sections' => $sections,
            'axles' => self::isSemi($kind)
                ? self::semiAxles(array_values($slots), $cols, $capacityKg, $busy)
                : self::axles(array_values($slots), $cols, $capacityKg, $busy),
            'counts' => [
                'loaded' => collect($orders)->where('state', 'loaded')->count(),
                'staged' => collect($orders)->where('state', 'picked')->count(),
                'remaining' => collect($orders)->where('state', 'planned')->count(),
                'gone' => collect($orders)->where('state', 'gone')->count(),
            ],
        ];
    }

    /**
     * Estimated axle loads of a rigid two-axle vehicle. The tare is assumed equal
     * to the payload capacity (65 % on the front axle); each limit is set so that
     * a full, evenly spread load reaches 90 %. Returns the two axles plus the
     * centre of gravity of the cargo along the body (0 % = front, 100 % = door).
     *
     * @param  list<array<string, mixed>>  $slots
     * @return list<array{key: string, kg: float, limit: float, pct: int, level: string}>
     */
    private static function axles(array $slots, int $cols, float $capacityKg, callable $busy): array
    {
        $pos = fn (int $col) => self::BODY_START + ($col - 0.5) / $cols * (self::BODY_END - self::BODY_START);
        $capacity = $capacityKg > 0 ? $capacityKg : 1000.0;
        $tare = $capacity;

        $front = $tare * 0.65;
        $rear = $tare * 0.35;
        $cargo = 0.0;
        $moment = 0.0;
        foreach ($slots as $s) {
            if (! $busy($s)) {
                continue;
            }
            $p = $pos($s['col']);
            $rear += $s['kg'] * $p;
            $front += $s['kg'] * (1 - $p);
            $cargo += $s['kg'];
            $moment += $s['kg'] * ($s['col'] - 0.5) / $cols;
        }

        // Limits from a full, evenly spread load.
        $mid = (self::BODY_START + self::BODY_END) / 2;
        $frontLimit = ($tare * 0.65 + $capacity * (1 - $mid)) / 0.9;
        $rearLimit = ($tare * 0.35 + $capacity * $mid) / 0.9;

        $level = fn (int $pct) => $pct > 100 ? 'over' : ($pct >= 92 ? 'warn' : 'ok');
        $fp = (int) round($front / $frontLimit * 100);
        $rp = (int) round($rear / $rearLimit * 100);
        $cg = $cargo > 0 ? (int) round($moment / $cargo * 100) : 50;

        return [
            ['key' => 'front', 'kg' => round($front), 'limit' => round($frontLimit), 'pct' => $fp, 'level' => $level($fp)],
            ['key' => 'rear', 'kg' => round($rear), 'limit' => round($rearLimit), 'pct' => $rp, 'level' => $level($rp)],
            // Centre of gravity: ideal between 35 % and 65 % of the body length.
            ['key' => 'cg', 'kg' => round($cargo), 'limit' => 0.0, 'pct' => $cg, 'level' => $cargo == 0 || ($cg >= 35 && $cg <= 65) ? 'ok' : 'warn'],
        ];
    }

    private static function typeOf(?Vehicle $vehicle): string
    {
        return $vehicle?->type instanceof VehicleType ? $vehicle->type->value : (string) ($vehicle?->type ?? 'van');
    }

    /**
     * Pallet places as [rows across the width, columns along the body].
     *
     * @return array{0: int, 1: int}
     */
    public static function grid(?Vehicle $vehicle): array
    {
        $type = self::typeOf($vehicle);
        $pallets = max(1, (int) ($vehicle?->capacity_pallets ?: (self::DEFAULT_PALLETS[$type] ?? 8)));
        $rows = $pallets >= 12 ? 3 : ($pallets >= 4 ? 2 : 1);

        return [$rows, (int) ceil($pallets / $rows)];
    }

    /**
     * How a vehicle is drawn: its model's marked photo, else the built-in image of
     * its model's kind or of its type and size. Positions in % of the image.
     *
     * @return array{kind: string, image: string, ratio: float, box: array, axles: array<string, float>, rows: int, cols: int, custom: bool}
     */
    public static function look(?Vehicle $vehicle, ?VehicleModel $model = null): array
    {
        [$rows, $cols] = self::grid($vehicle);
        $kind = in_array($model?->kind, self::KINDS, true) ? $model->kind : self::kindOf(self::typeOf($vehicle), $rows * $cols);
        $art = self::ART[$kind];
        $look = ['kind' => $kind, 'image' => asset($art['image']), 'ratio' => $art['ratio'], 'box' => $art['box'],
            'axles' => $art['axles'], 'rows' => $rows, 'cols' => $cols, 'custom' => false];

        if ($own = $model?->art(array_keys($art['axles']), $art['axles'])) {
            $look = ['image' => $model->photoUrl(), 'ratio' => $own['ratio'], 'box' => $own['box'], 'axles' => $own['axles'], 'custom' => true] + $look;
        }

        return $look;
    }

    /** Built-in image for a vehicle type and size (see ART). */
    public static function kindOf(?string $type, ?int $pallets): string
    {
        $pallets = (int) $pallets;

        return match (true) {
            $type === 'refrigerated' && $pallets >= self::SEMI_PALLETS => 'reefer',
            $type === 'truck' && $pallets >= self::SEMI_PALLETS => 'semi',
            in_array($type, ['truck', 'refrigerated'], true) => $pallets >= self::RIGID_PALLETS ? 'rigid' : 'small',
            default => $pallets >= self::RIGID_PALLETS ? 'medium' : 'van',
        };
    }

    /**
     * Estimated axle loads of a tractor with a semi-trailer. Kingpin at 9 % and the trailer
     * tandem at 80 % of the trailer length; the kingpin load goes 15 % to the front axle and
     * 85 % to the drive axle. Tractor tare = 60 % and trailer tare = 50 % of the payload
     * capacity. As for the rigid truck, each limit is what a full, even load reaches at 90 %.
     *
     * @param  list<array<string, mixed>>  $slots
     * @return list<array{key: string, kg: float, limit: float, pct: int, level: string}>
     */
    private static function semiAxles(array $slots, int $cols, float $capacityKg, callable $busy): array
    {
        $capacity = $capacityKg > 0 ? $capacityKg : 1000.0;
        $kingpin = 0.09;
        $tandem = 0.80;
        // [front, drive, trailer] for a load at fraction $f of the trailer length.
        $split = function (float $kg, float $f) use ($kingpin, $tandem): array {
            $rear = $kg * ($f - $kingpin) / ($tandem - $kingpin);
            $pin = $kg - $rear;

            return [$pin * 0.15, $pin * 0.85, $rear];
        };
        $add = fn (array $a, array $b) => [$a[0] + $b[0], $a[1] + $b[1], $a[2] + $b[2]];

        $tare = $add([$capacity * 0.6 * 0.7, $capacity * 0.6 * 0.3, 0.0], $split($capacity * 0.5, 0.5));
        $loads = $tare;
        $cargo = 0.0;
        $moment = 0.0;
        foreach ($slots as $s) {
            if (! $busy($s)) {
                continue;
            }
            $f = ($s['col'] - 0.5) / $cols;
            $loads = $add($loads, $split($s['kg'], $f));
            $cargo += $s['kg'];
            $moment += $s['kg'] * $f;
        }
        $full = $add($tare, $split($capacity, 0.5));

        $level = fn (int $pct) => $pct > 100 ? 'over' : ($pct >= 92 ? 'warn' : 'ok');
        $out = [];
        foreach (['front', 'drive', 'trailer'] as $i => $key) {
            $limit = $full[$i] / 0.9;
            $pct = (int) round($loads[$i] / $limit * 100);
            $out[] = ['key' => $key, 'kg' => round($loads[$i]), 'limit' => round($limit), 'pct' => $pct, 'level' => $level($pct)];
        }
        $cg = $cargo > 0 ? (int) round($moment / $cargo * 100) : 50;
        $out[] = ['key' => 'cg', 'kg' => round($cargo), 'limit' => 0.0, 'pct' => $cg, 'level' => $cargo == 0 || ($cg >= 35 && $cg <= 65) ? 'ok' : 'warn'];

        return $out;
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
