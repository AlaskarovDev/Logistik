<?php

namespace App\Filament\App\Pages;

use App\Models\Vehicle;
use App\Models\VehicleInspection;
use App\Models\WorkOrder;
use App\Services\Fleet\FleetService;
use BackedEnum;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Gate;
use UnitEnum;

class FleetDashboard extends Page
{
    protected string $view = 'filament.app.pages.fleet-dashboard';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedPresentationChartBar;

    protected static string|UnitEnum|null $navigationGroup = 'Avtopark';

    protected static ?int $navigationSort = 10;

    public string $month = '';

    public static function getNavigationLabel(): string
    {
        return __('Avtopark paneli');
    }

    public function getTitle(): string
    {
        return __('Avtopark paneli');
    }

    public static function canAccess(): bool
    {
        return Gate::allows('fleet.view');
    }

    public function mount(): void
    {
        $this->month = now()->format('Y-m');
    }

    /** @return array<string, mixed> */
    public function viewData(): array
    {
        $fleet = app(FleetService::class);
        $from = Carbon::createFromFormat('Y-m-d', $this->month.'-01')->startOfMonth();
        $to = $from->copy()->endOfMonth();
        $expiring = $fleet->expiringDocuments(30);
        $due = $fleet->dueMaintenance();

        return [
            'stats' => [
                ['label' => __('Aktiv maşınlar'), 'value' => Vehicle::query()->where('is_active', true)->count(), 'color' => '#0284c7'],
                ['label' => __('30 gündə bitən sənədlər'), 'value' => $expiring->count(), 'color' => $expiring->isEmpty() ? '#16a34a' : '#d97706'],
                ['label' => __('Vaxtı çatan servislər'), 'value' => $due->count(), 'color' => $due->isEmpty() ? '#16a34a' : '#d97706'],
                ['label' => __('Açıq qüsurlar'), 'value' => VehicleInspection::query()->where('status', 'defect')->count(), 'color' => '#dc2626'],
                ['label' => __('Açıq iş sifarişləri'), 'value' => WorkOrder::query()->whereIn('status', ['planned', 'in_progress'])->count(), 'color' => '#64748b'],
            ],
            'consumption' => $fleet->consumptionReport($from, $to),
            'expiring' => $expiring->take(15),
            'due' => $due->take(15),
        ];
    }
}
