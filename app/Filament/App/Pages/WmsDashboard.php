<?php

namespace App\Filament\App\Pages;

use App\Models\Wms\LocationItem;
use App\Models\Wms\PickList;
use App\Models\Wms\Receipt;
use App\Models\Wms\StockLevel;
use App\Models\Wms\WarehouseTask;
use BackedEnum;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Gate;
use UnitEnum;

class WmsDashboard extends Page
{
    protected string $view = 'filament.app.pages.wms-dashboard';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedPresentationChartBar;

    protected static string|UnitEnum|null $navigationGroup = 'Anbar (WMS)';

    protected static ?int $navigationSort = 1;

    public static function getNavigationLabel(): string
    {
        return __('Anbar paneli');
    }

    public function getTitle(): string
    {
        return __('Anbar paneli');
    }

    public static function canAccess(): bool
    {
        return Gate::any(['wms_reports.view', 'stock.view']);
    }

    /** @return array<string, int|float|string> */
    public function stats(): array
    {
        $available = StockLevel::query()->where('status', 'available')->where('quantity', '>', 0);

        return [
            'skus' => (clone $available)->distinct()->count('item_id'),
            'units' => round((float) (clone $available)->sum('quantity'), 3),
            'tasks' => WarehouseTask::query()->whereIn('status', ['open', 'in_progress'])
                ->selectRaw('type, COUNT(*) as n')->groupBy('type')->orderBy('type')->pluck('n', 'type')->all(),
            'receipts_today' => Receipt::query()->whereIn('status', ['expected', 'receiving'])->whereDate('expected_at', '<=', today())->count(),
            'picking' => PickList::query()->whereIn('status', ['open', 'in_progress'])->count(),
            'expiring' => StockLevel::query()->where('quantity', '>', 0)
                ->whereHas('lot', fn ($q) => $q->whereNotNull('expiry_date')->whereDate('expiry_date', '<=', today()->addDays(30)->toDateString()))
                ->distinct()->count('lot_id'),
        ];
    }

    /** @return Collection<int, StockLevel> */
    public function expiringLots(): Collection
    {
        return StockLevel::query()->with(['item', 'lot', 'location'])
            ->where('quantity', '>', 0)
            ->join('lots', 'lots.id', '=', 'stock_levels.lot_id')
            ->whereNotNull('lots.expiry_date')
            ->whereDate('lots.expiry_date', '<=', today()->addDays(30)->toDateString())
            ->orderBy('lots.expiry_date')->orderBy('stock_levels.id')
            ->select('stock_levels.*')
            ->limit(25)->get();
    }

    /** @return Collection<int, array{face: LocationItem, on_hand: float}> */
    public function lowPickFaces(): Collection
    {
        return LocationItem::query()->with(['location', 'item'])->where('min_qty', '>', 0)->orderBy('id')->get()
            ->map(fn (LocationItem $face) => [
                'face' => $face,
                'on_hand' => round((float) StockLevel::query()->where('location_id', $face->location_id)
                    ->where('item_id', $face->item_id)->where('status', 'available')->sum('quantity'), 3),
            ])
            ->filter(fn (array $row) => $row['on_hand'] < $row['face']->min_qty)
            ->take(25)->values();
    }
}
