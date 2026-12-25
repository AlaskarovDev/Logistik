<?php

namespace App\Filament\App\Pages;

use App\Enums\TripStatus;
use App\Models\Driver;
use App\Models\GpsPing;
use App\Models\Trip;
use BackedEnum;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Gate;
use UnitEnum;

/** Today's drivers at a glance: trip status, speed, load and progress. */
class DriverRoster extends Page
{
    protected string $view = 'filament.app.pages.driver-roster';

    protected static ?string $slug = 'driver-roster';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedUserGroup;

    protected static string|UnitEnum|null $navigationGroup = 'Əməliyyatlar';

    protected static ?int $navigationSort = 26;

    /** A stop whose ETA is this much later than planned marks the trip as late. */
    public const LATE_MINUTES = 15;

    public string $filter = 'all';

    public string $search = '';

    public static function getNavigationLabel(): string
    {
        return __('Sürücülər paneli');
    }

    public function getTitle(): string
    {
        return __('Sürücülər');
    }

    public static function canAccess(): bool
    {
        return Gate::allows('drivers.view') && Gate::allows('trips.view');
    }

    public function setFilter(string $filter): void
    {
        $this->filter = in_array($filter, ['all', 'go', 'late', 'ready', 'idle', 'off'], true) ? $filter : 'all';
    }

    /**
     * One row per active driver.
     *
     * @return Collection<int, array<string, mixed>>
     */
    public function rows(): Collection
    {
        $drivers = Driver::query()->with(['defaultVehicle', 'absences'])->where('is_active', true)->orderBy('name')->get();

        $trips = Trip::query()->with(['vehicle', 'stops'])
            ->whereIn('driver_id', $drivers->pluck('id'))
            ->whereDate('planned_date', today())
            ->whereIn('status', [TripStatus::Ready->value, TripStatus::InProgress->value, TripStatus::Completed->value])
            ->orderBy('number')->get()
            // In progress first, then ready, then finished.
            ->sortBy(fn (Trip $t) => match ($t->status) {
                TripStatus::InProgress => 0, TripStatus::Ready => 1, default => 2,
            })->groupBy('driver_id');

        $speeds = GpsPing::query()->whereIn('driver_id', $drivers->pluck('id'))
            ->where('recorded_at', '>=', now()->subMinutes(15))
            ->orderBy('recorded_at')->get(['driver_id', 'speed_kmh'])
            ->groupBy('driver_id')->map(fn ($p) => $p->last()->speed_kmh);

        return $drivers->map(function (Driver $d) use ($trips, $speeds) {
            /** @var Trip|null $trip */
            $trip = $trips->get($d->id)?->first();
            $vehicle = $trip?->vehicle ?? $d->defaultVehicle;
            $done = $trip ? $trip->stops->filter(fn ($s) => $s->status->isDone())->count() : 0;
            $total = $trip?->stops->count() ?? 0;
            $next = $trip?->stops->sortBy('sequence')->first(fn ($s) => ! $s->status->isDone());
            $late = $trip?->status === TripStatus::InProgress && $next?->eta_at && $next->planned_arrival_at
                && $next->eta_at->gt($next->planned_arrival_at->copy()->addMinutes(self::LATE_MINUTES));

            $state = match (true) {
                $trip === null || $trip->status === TripStatus::Completed => $d->absenceOn(today()) ? 'off' : 'idle',
                $late => 'late',
                $trip->status === TripStatus::InProgress => 'go',
                default => 'ready',
            };
            $capacity = (float) ($vehicle?->capacity_kg ?? 0);

            return [
                'driver' => $d,
                'trip' => $trip,
                'vehicle' => $vehicle,
                'state' => $state,
                'speed' => $d->isOnline() ? $speeds->get($d->id) : null,
                'online' => $d->isOnline(),
                'battery' => $d->last_battery,
                'load_pct' => $trip && $capacity > 0 ? (int) min(100, round(($trip->peak_weight_kg ?? $trip->total_weight_kg) / $capacity * 100)) : null,
                'load_kg' => $trip?->total_weight_kg,
                'done' => $done,
                'total' => $total,
                'next' => $next,
            ];
        });
    }

    public function visibleRows(Collection $rows): Collection
    {
        $q = mb_strtolower(trim($this->search));

        return $rows
            ->when($this->filter !== 'all', fn (Collection $rows) => $rows->where('state', $this->filter))
            ->when($q !== '', fn (Collection $rows) => $rows->filter(fn ($r) => str_contains(mb_strtolower(implode(' ', [
                $r['driver']->name, $r['driver']->code, $r['vehicle']?->plate, $r['trip']?->number,
            ])), $q)))
            ->values();
    }

    public static function stateLabel(string $state): string
    {
        return match ($state) {
            'go' => __('Yolda'),
            'late' => __('Gecikir'),
            'ready' => __('Hazır'),
            'off' => __('İşdə deyil'),
            default => __('Boşda'),
        };
    }
}
