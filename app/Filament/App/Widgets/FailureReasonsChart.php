<?php

namespace App\Filament\App\Widgets;

use App\Enums\OrderStatus;
use App\Models\OrderEvent;
use App\Models\Reason;
use Filament\Widgets\ChartWidget;
use Illuminate\Support\Facades\Gate;

class FailureReasonsChart extends ChartWidget
{
    protected static ?int $sort = 3;

    protected ?string $maxHeight = '280px';

    public function getHeading(): string
    {
        return __('Çatdırılmama səbəbləri (30 gün)');
    }

    public static function canView(): bool
    {
        return Gate::allows('orders.view');
    }

    protected function getType(): string
    {
        return 'doughnut';
    }

    protected function getData(): array
    {
        $counts = OrderEvent::query()->where('to_status', OrderStatus::Failed->value)
            ->where('created_at', '>=', today()->subDays(29))
            ->get(['reason_id'])->countBy(fn ($e) => $e->reason_id ?? 0)->sortDesc();
        $names = Reason::query()->whereIn('id', $counts->keys())->pluck('name', 'id');
        $palette = ['#dc2626', '#ea580c', '#d97706', '#ca8a04', '#9333ea', '#2563eb', '#0891b2', '#64748b'];

        return [
            'datasets' => [[
                'data' => $counts->values()->all(),
                'backgroundColor' => $counts->keys()->values()->map(fn ($k, $i) => $palette[$i % count($palette)])->all(),
            ]],
            'labels' => $counts->keys()->map(fn ($id) => $names[$id] ?? __('Səbəbsiz'))->values()->all(),
        ];
    }
}
