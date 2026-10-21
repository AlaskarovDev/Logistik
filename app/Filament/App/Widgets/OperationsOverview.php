<?php

namespace App\Filament\App\Widgets;

use App\Enums\OrderStatus;
use App\Enums\TripStatus;
use App\Models\Order;
use App\Models\Payment;
use App\Models\Trip;
use Filament\Widgets\StatsOverviewWidget;
use Filament\Widgets\StatsOverviewWidget\Stat;
use Illuminate\Support\Facades\Gate;

class OperationsOverview extends StatsOverviewWidget
{
    protected static ?int $sort = 1;

    protected static bool $isLazy = false;

    public static function canView(): bool
    {
        return Gate::any(['orders.view', 'trips.view', 'payments.view']);
    }

    protected function getStats(): array
    {
        $stats = [];
        $today = today()->toDateString();

        if (Gate::allows('orders.view')) {
            $counts = Order::query()->whereDate('delivery_date', $today)
                ->selectRaw('status, COUNT(*) as c')->groupBy('status')->pluck('c', 'status');
            $get = fn (OrderStatus ...$s) => (int) collect($s)->sum(fn ($st) => $counts[$st->value] ?? 0);

            $stats[] = Stat::make(__('Bu günün sifarişləri'), $counts->sum())
                ->description(__('yeni :n · plan :p · yolda :t · çatdırılıb :d', [
                    'n' => $get(OrderStatus::New),
                    'p' => $get(OrderStatus::Planned, OrderStatus::Picking, OrderStatus::Picked, OrderStatus::Loaded),
                    't' => $get(OrderStatus::InTransit),
                    'd' => $get(OrderStatus::Delivered, OrderStatus::PartiallyDelivered),
                ]))
                ->color('primary');

            $pool = Order::query()->whereIn('status', [OrderStatus::New->value, OrderStatus::Failed->value])
                ->where(fn ($q) => $q->whereDate('delivery_date', '<=', today()->addDay()->toDateString())->orWhereNull('delivery_date'))
                ->count();
            $stats[] = Stat::make(__('Planlanmamış (sabaha qədər)'), $pool)
                ->color($pool > 0 ? 'warning' : 'success');
        }

        if (Gate::allows('trips.view')) {
            $trips = Trip::query()->whereDate('planned_date', $today)
                ->selectRaw('status, COUNT(*) as c')->groupBy('status')->pluck('c', 'status');
            $stats[] = Stat::make(__('Bu günün reysləri'), $trips->except(TripStatus::Cancelled->value)->sum())
                ->description(__('hazır :r · yolda :p · bitib :c', [
                    'r' => (int) ($trips[TripStatus::Ready->value] ?? 0),
                    'p' => (int) ($trips[TripStatus::InProgress->value] ?? 0),
                    'c' => (int) ($trips[TripStatus::Completed->value] ?? 0),
                ]));
        }

        if (Gate::allows('payments.view')) {
            $collected = (float) Payment::query()->whereDate('collected_at', $today)->sum('amount');
            $held = (float) Payment::query()->where('status', Payment::STATUS_COLLECTED)->where('method', 'cash')->sum('amount');
            $stats[] = Stat::make(__('Bu gün toplanıb (COD)'), number_format($collected, 2))
                ->description(__('Sürücülərdə nağd: :h', ['h' => number_format($held, 2)]))
                ->color($held > 0 ? 'warning' : 'success');
        }

        return $stats;
    }
}
