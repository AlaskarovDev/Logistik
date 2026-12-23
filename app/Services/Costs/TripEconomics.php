<?php

namespace App\Services\Costs;

use App\Enums\OrderStatus;
use App\Enums\StopStatus;
use App\Enums\TripStatus;
use App\Models\Driver;
use App\Models\FuelLog;
use App\Models\Order;
use App\Models\Trip;
use App\Models\Vehicle;
use App\Support\Tenancy\CurrentTenant;

/**
 * What a trip costs and brings in. While the trip is open the figures are
 * estimates from the plan; closing it freezes them (prices and rates may
 * change later). Extra expenses are always added live.
 */
class TripEconomics
{
    /** @var array<string, float|null> */
    private array $fuelPrices = [];

    public function __construct(private CurrentTenant $current)
    {
    }

    /** Freeze the figures of a closed trip (its failed orders leave it later). */
    public function snapshot(Trip $trip): void
    {
        $trip->economics = $this->calculate($trip->fresh());
        $trip->saveQuietly();
    }

    /**
     * @return array{km: float, km_actual: bool, fuel_l: float|null, fuel_price: float|null, fuel: float, vehicle: float, driver: float, fees: float, goods: float, stops: int, missing: list<string>, expenses: float, total: float, profit: float, per_stop: float|null, per_km: float|null, pct_of_goods: float|null, estimate: bool}
     */
    public function for(Trip $trip): array
    {
        $trip->loadMissing('expenses');
        $e = $trip->economics ?? $this->calculate($trip);
        $expenses = round($trip->expenses->sum('amount'), 2);
        $total = round($e['fuel'] + $e['vehicle'] + $e['driver'] + $expenses, 2);

        return $e + [
            'expenses' => $expenses,
            'total' => $total,
            'profit' => round($e['fees'] - $total, 2),
            'per_stop' => $e['stops'] > 0 ? round($total / $e['stops'], 2) : null,
            'per_km' => $e['km'] > 0 ? round($total / $e['km'], 2) : null,
            'pct_of_goods' => $e['goods'] > 0 ? round($total / $e['goods'] * 100, 2) : null,
            'estimate' => $trip->status !== TripStatus::Completed,
        ];
    }

    private function calculate(Trip $trip): array
    {
        $closed = $trip->status === TripStatus::Completed;
        $trip->loadMissing(['vehicle', 'driver', 'stops']);
        // Always queried: lists load the relation with a few columns only.
        $all = $trip->orders()->when($closed, fn ($q) => $q->with('lines'))->get();
        $odometer = $closed && $trip->start_odometer_km && $trip->end_odometer_km > $trip->start_odometer_km
            ? $trip->end_odometer_km - $trip->start_odometer_km : null;
        $km = (float) ($odometer ?? round($trip->planned_distance_m / 1000, 1));

        $missing = [];
        $vehicle = $trip->vehicle;
        $norm = $vehicle?->fuel_norm_l100;
        $liters = $norm ? round($km * $norm / 100, 2) : null;
        $price = $vehicle ? $this->fuelPrice($vehicle, $trip) : null;
        if ($liters === null) {
            $missing[] = __('maşının yanacaq norması');
        } elseif ($price === null) {
            $missing[] = __('yanacağın qiyməti');
        }
        if (! $vehicle?->cost_per_km) {
            $missing[] = __('maşının 1 km xərci');
        }

        $stops = $closed
            ? $trip->stops->filter(fn ($s) => in_array($s->status, [StopStatus::Completed, StopStatus::Partial], true))->count()
            : $trip->stops->count();
        $orders = $closed
            ? $all->filter(fn (Order $o) => in_array($o->status, [OrderStatus::Delivered, OrderStatus::PartiallyDelivered, OrderStatus::Returned], true))
            : $all;

        return [
            'km' => $km,
            'km_actual' => $odometer !== null,
            'fuel_l' => $liters,
            'fuel_price' => $price,
            'fuel' => round(($liters ?? 0) * ($price ?? 0), 2),
            'vehicle' => round($km * ($vehicle?->cost_per_km ?? 0), 2),
            'driver' => $this->driverPay($trip->driver, $km, $stops, $missing),
            'fees' => round($orders->sum(fn (Order $o) => (float) $o->delivery_fee), 2),
            'goods' => round($orders->reject(fn (Order $o) => $o->type->isCollected())->sum(fn (Order $o) => $this->goodsValue($o, $closed)), 2),
            'stops' => $stops,
            'missing' => $missing,
        ];
    }

    private function driverPay(?Driver $driver, float $km, int $stops, array &$missing): float
    {
        if ($driver === null || ($driver->pay_per_trip === null && $driver->pay_per_stop === null && $driver->pay_per_km === null)) {
            $missing[] = __('sürücünün haqqı');

            return 0.0;
        }

        return round((float) $driver->pay_per_trip + $stops * (float) $driver->pay_per_stop + $km * (float) $driver->pay_per_km, 2);
    }

    /** A closed trip counts what was handed over, an open one what is on board. */
    private function goodsValue(Order $order, bool $closed): float
    {
        return $closed
            ? $order->lines->sum(fn ($l) => $l->quantity > 0 ? $l->amount * min(1, ($l->delivered_qty ?? 0) / $l->quantity) : 0)
            : (float) $order->total_amount;
    }

    /** What the vehicle really paid in the 90 days before the trip, else the company's price list. */
    private function fuelPrice(Vehicle $vehicle, Trip $trip): ?float
    {
        $until = $trip->planned_date->copy()->endOfDay();

        return $this->fuelPrices["{$vehicle->id}|{$until->toDateString()}"] ??= (function () use ($vehicle, $until) {
            $paid = FuelLog::query()->where('vehicle_id', $vehicle->id)->where('amount', '>', 0)->where('liters', '>', 0)
                ->whereBetween('filled_at', [$until->copy()->subDays(90), $until])
                ->selectRaw('sum(amount) as amount, sum(liters) as liters')->toBase()->first();
            if ($paid?->liters > 0) {
                return round($paid->amount / $paid->liters, 4);
            }
            $price = $this->current->getOrFail()->setting('costs.fuel_prices.'.($vehicle->fuel_type ?: 'diesel'));

            return $price ? (float) $price : null;
        })();
    }
}
