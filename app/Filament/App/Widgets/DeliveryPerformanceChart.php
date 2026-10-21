<?php

namespace App\Filament\App\Widgets;

use App\Enums\OrderStatus;
use App\Models\OrderEvent;
use Filament\Widgets\ChartWidget;
use Illuminate\Support\Facades\Gate;

class DeliveryPerformanceChart extends ChartWidget
{
    protected static ?int $sort = 2;

    protected ?string $maxHeight = '280px';

    public function getHeading(): string
    {
        return __('Çatdırılma nəticələri (14 gün)');
    }

    public static function canView(): bool
    {
        return Gate::allows('orders.view');
    }

    protected function getType(): string
    {
        return 'line';
    }

    protected function getData(): array
    {
        $from = today()->subDays(13);
        $tracked = [OrderStatus::Delivered, OrderStatus::PartiallyDelivered, OrderStatus::Failed];

        $events = OrderEvent::query()->where('created_at', '>=', $from)
            ->whereIn('to_status', array_map(fn ($s) => $s->value, $tracked))
            ->get(['to_status', 'created_at']);

        $days = collect(range(0, 13))->map(fn ($i) => $from->copy()->addDays($i)->toDateString());
        $series = [];
        foreach ($tracked as $status) {
            $byDay = $events->filter(fn ($e) => $e->to_status === $status)
                ->countBy(fn ($e) => $e->created_at->toDateString());
            $series[$status->value] = $days->map(fn ($d) => $byDay[$d] ?? 0)->all();
        }

        return [
            'datasets' => [
                ['label' => OrderStatus::Delivered->getLabel(), 'data' => $series['delivered'], 'borderColor' => '#16a34a', 'backgroundColor' => '#16a34a'],
                ['label' => OrderStatus::PartiallyDelivered->getLabel(), 'data' => $series['partially_delivered'], 'borderColor' => '#d97706', 'backgroundColor' => '#d97706'],
                ['label' => OrderStatus::Failed->getLabel(), 'data' => $series['failed'], 'borderColor' => '#dc2626', 'backgroundColor' => '#dc2626'],
            ],
            'labels' => $days->map(fn ($d) => substr($d, 8, 2).'.'.substr($d, 5, 2))->all(),
        ];
    }
}
