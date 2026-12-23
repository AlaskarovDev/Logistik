<?php

namespace App\Filament\App\Pages;

use App\Enums\StopStatus;
use App\Enums\TripStatus;
use App\Models\Driver;
use App\Models\GpsPing;
use App\Models\Region;
use App\Models\Trip;
use BackedEnum;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Gate;
use UnitEnum;

class LiveTracking extends Page
{
    protected string $view = 'filament.app.pages.live-tracking';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedSignal;

    protected static string|UnitEnum|null $navigationGroup = 'Əməliyyatlar';

    protected static ?int $navigationSort = 25;

    public bool $showTracks = true;

    // Filters
    public ?int $regionId = null;

    public ?int $driverId = null;

    public string $status = '';

    public bool $onlineOnly = false;

    public string $search = '';

    /** Trip highlighted on the map and shown in the bottom card. */
    public ?int $selectedTripId = null;

    public static function getNavigationLabel(): string
    {
        return __('Dispetçer');
    }

    public function getTitle(): string
    {
        return __('Dispetçer');
    }

    public function selectTrip(int $id): void
    {
        $this->selectedTripId = $id;
        $this->focusNext = true;
        $this->refresh();
        $this->focusNext = false;
    }

    /** The selected trip, or the first in-progress/active one when nothing (valid) is selected. */
    public function selectedTrip(Collection $trips): ?Trip
    {
        return $trips->firstWhere('id', $this->selectedTripId)
            ?? $trips->first(fn (Trip $t) => $t->status === TripStatus::InProgress)
            ?? $trips->first();
    }

    /** Stop-progress and live figures of a trip for the list and the bottom card. */
    public function tripSummary(Trip $trip): array
    {
        $stops = $trip->stops->sortBy('sequence')->values();
        $done = $stops->filter(fn ($s) => $s->status->isDone())->count();
        $next = $stops->first(fn ($s) => ! $s->status->isDone());
        $late = $trip->status === TripStatus::InProgress && $next?->eta_at && $next->planned_arrival_at
            && $next->eta_at->gt($next->planned_arrival_at->copy()->addMinutes(DriverRoster::LATE_MINUTES));

        return [
            'done' => $done,
            'total' => $stops->count(),
            'pct' => $stops->count() ? (int) round($done / $stops->count() * 100) : 0,
            'next' => $next,
            'state' => $late ? 'late' : ($trip->status === TripStatus::InProgress ? 'go' : 'ready'),
            'left_km' => round($stops->reject(fn ($s) => $s->status->isDone())->sum('distance_from_prev_m') / 1000, 1),
            'eta' => ($stops->last()?->eta_at ?? $trip->planned_end_at)?->format('H:i'),
            'stops' => $stops,
        ];
    }

    public static function canAccess(): bool
    {
        return Gate::allows('tracking.view');
    }

    public function updated(): void
    {
        $this->refresh();
    }

    public function resetFilters(): void
    {
        $this->reset(['regionId', 'driverId', 'status', 'onlineOnly', 'search']);
        $this->refresh();
    }

    public function regions(): Collection
    {
        return Region::query()->active()->get(['id', 'name']);
    }

    public function drivers(): Collection
    {
        return Driver::query()->where('is_active', true)->orderBy('name')->get(['id', 'code', 'name']);
    }

    public function hasFilters(): bool
    {
        return $this->regionId || $this->driverId || $this->status !== '' || $this->onlineOnly || trim($this->search) !== '';
    }

    public function activeTrips(): Collection
    {
        $like = '%'.trim($this->search).'%';

        return Trip::query()->with(['driver', 'vehicle', 'stops.customer'])
            ->whereIn('status', $this->status !== '' ? [$this->status] : [TripStatus::Ready->value, TripStatus::InProgress->value])
            ->whereDate('planned_date', '>=', today()->subDay())
            ->when($this->regionId, fn (Builder $query) => $query->where('region_id', $this->regionId))
            ->when($this->driverId, fn (Builder $query) => $query->where('driver_id', $this->driverId))
            ->when($this->onlineOnly, fn (Builder $query) => $query->whereHas('driver', fn (Builder $query) => $query->where('last_seen_at', '>=', now()->subMinutes(10))))
            ->when(trim($this->search) !== '', fn (Builder $query) => $query->where(fn (Builder $query) => $query
                ->where('number', 'like', $like)
                ->orWhereHas('vehicle', fn (Builder $query) => $query->where('plate', 'like', $like))
                ->orWhereHas('orders', fn (Builder $query) => $query->where('number', 'like', $like)->orWhere('waybill_no', 'like', $like))
                ->orWhereHas('stops.customer', fn (Builder $query) => $query->where('name', 'like', $like)->orWhere('code', 'like', $like))))
            ->orderBy('number')->get();
    }

    /** Zoom the map to the selected trip on the next render (set by a click, not by polling). */
    protected bool $focusNext = false;

    public function refresh(): void
    {
        $this->dispatch('live-map', data: $this->mapData());
    }

    public function mapData(): array
    {
        $trips = $this->activeTrips();
        $tripsByDriver = $trips->keyBy('driver_id');
        $drivers = Driver::query()->whereNotNull('last_lat')->where('last_seen_at', '>=', now()->subDay())
            // With filters only the drivers of the matching trips are shown.
            ->when($this->hasFilters(), fn (Builder $query) => $query->whereIn('id', $trips->pluck('driver_id')->filter()))
            ->get();

        $tracks = $this->showTracks && $drivers->isNotEmpty()
            ? GpsPing::query()->whereIn('driver_id', $drivers->pluck('id'))->where('recorded_at', '>=', now()->subHours(3))
                ->orderBy('recorded_at')->get(['driver_id', 'lat', 'lng'])->groupBy('driver_id')
            : collect();

        $selected = $this->selectedTrip($trips);

        return [
            'selected' => $selected?->id,
            'routes' => $trips->map(fn (Trip $t) => [
                'id' => $t->id,
                'selected' => $t->id === $selected?->id,
                'line' => $t->route_geometry ?: $t->stops->sortBy('sequence')->filter(fn ($s) => $s->lat !== null)->map(fn ($s) => [(float) $s->lat, (float) $s->lng])->values()->all(),
            ])->filter(fn ($r) => count($r['line']) > 1)->values()->all(),
            'drivers' => $drivers->map(fn (Driver $d) => [
                'name' => $d->name,
                'lat' => $d->last_lat,
                'lng' => $d->last_lng,
                'online' => $d->isOnline(),
                'battery' => $d->last_battery,
                'mock' => $d->last_is_mock ? __('Saxta GPS!') : null,
                'seen' => $d->last_seen_at?->diffForHumans(),
                'trip' => $tripsByDriver->get($d->id)?->number,
                'plate' => $tripsByDriver->get($d->id)?->vehicle?->plate,
                'selected' => $selected !== null && $tripsByDriver->get($d->id)?->id === $selected->id,
                'track' => ($tracks->get($d->id) ?? collect())->map(fn ($p) => [$p->lat, $p->lng])->values()->all(),
            ])->values()->all(),
            'stops' => $trips->flatMap(fn (Trip $t) => $t->stops->filter(fn ($s) => $s->lat !== null)->map(fn ($s) => [
                'lat' => $s->lat, 'lng' => $s->lng, 'seq' => $s->sequence, 'trip' => $t->number, 'name' => $s->customer?->name,
                'selected' => $t->id === $selected?->id,
                'color' => match ($s->status) {
                    StopStatus::Completed => '#16a34a', StopStatus::Partial => '#d97706', StopStatus::Failed => '#dc2626', default => '#2563eb',
                },
            ]))->values()->all(),
            'fit' => $this->hasFilters(),
            'focus' => $this->focusNext,
        ];
    }
}
