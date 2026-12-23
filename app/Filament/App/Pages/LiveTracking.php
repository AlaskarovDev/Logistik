<?php

namespace App\Filament\App\Pages;

use App\Enums\StopStatus;
use App\Enums\TripStatus;
use App\Models\Driver;
use App\Models\GpsPing;
use App\Models\Region;
use App\Models\Trip;
use App\Models\Vehicle;
use App\Models\VehiclePosition;
use App\Support\Geo\Geo;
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

    /**
     * The GPS device in the vehicle replaces the phone when it reported last;
     * drivers whose phone was never seen appear thanks to it.
     *
     * @return array{0: Collection, 1: Collection, 2: Collection<int, Vehicle>} drivers, tracks and vehicles by driver id
     */
    private function withTrackers(Collection $trips, Collection $drivers, Collection $tracks): array
    {
        $vehicles = $trips->filter(fn (Trip $t) => $t->driver !== null && $t->vehicle?->last_lat !== null && $t->vehicle->last_seen_at?->gt(now()->subDay())
                && ($t->driver->last_seen_at === null || $t->vehicle->last_seen_at->gt($t->driver->last_seen_at)))
            ->mapWithKeys(fn (Trip $t) => [$t->driver_id => $t->vehicle]);
        $drivers = $drivers->concat($trips->pluck('driver')->filter(fn (?Driver $d) => $d && $vehicles->has($d->id)))->unique('id')->values();

        if ($this->showTracks && $vehicles->isNotEmpty()) {
            $byVehicle = VehiclePosition::query()->whereIn('vehicle_id', $vehicles->pluck('id'))->where('recorded_at', '>=', now()->subHours(3))
                ->orderBy('recorded_at')->get(['vehicle_id', 'lat', 'lng'])->groupBy('vehicle_id');
            foreach ($vehicles as $driverId => $vehicle) {
                $tracks->put($driverId, $byVehicle->get($vehicle->id) ?? collect());
            }
        }

        return [$drivers, $tracks, $vehicles];
    }

    /** Vehicles with a GPS device that have no driver on the map. */
    private function otherVehicles(Collection $trips, Collection $drivers, ?Trip $selected): Collection
    {
        $byVehicle = $trips->keyBy('vehicle_id');
        $shown = $trips->whereIn('driver_id', $drivers->pluck('id'))->pluck('vehicle_id')->filter();

        return Vehicle::query()->where('is_active', true)->whereNotNull('last_lat')->where('last_seen_at', '>=', now()->subDay())
            ->whereNotIn('id', $shown)
            ->when($this->hasFilters(), fn (Builder $query) => $query->whereIn('id', $trips->pluck('vehicle_id')->filter()))
            ->get()->map(fn (Vehicle $v) => [
                'name' => $v->label(), 'plate' => $v->plate, 'lat' => $v->last_lat, 'lng' => $v->last_lng, 'online' => $v->isOnline(),
                'battery' => null, 'mock' => null, 'temp' => $this->temperature($v), 'seen' => $v->last_seen_at->diffForHumans(),
                'trip' => $byVehicle->get($v->id)?->number, 'selected' => $selected !== null && $selected->vehicle_id === $v->id, 'track' => [],
            ]);
    }

    private function warning(Driver $driver, ?Vehicle $vehicle): ?string
    {
        if ($driver->last_is_mock) {
            return __('Saxta GPS!');
        }
        // Phone and vehicle both live but far apart: the phone is not in the vehicle.
        if ($driver->isOnline() && $vehicle?->isOnline() && $driver->last_lat !== null) {
            $km = Geo::distance($driver->last_lat, $driver->last_lng, $vehicle->last_lat, $vehicle->last_lng) / 1000;
            if ($km > 2) {
                return __('Telefon maşından :km km uzaqdadır', ['km' => round($km, 1)]);
            }
        }

        return null;
    }

    /** @return array{text: string, bad: bool}|null */
    private function temperature(?Vehicle $vehicle): ?array
    {
        return $vehicle?->last_temp_c !== null && $vehicle->last_temp_at?->gt(now()->subHours(2))
            ? ['text' => $vehicle->last_temp_c.' °C', 'bad' => $vehicle->temperatureOutOfRange()] : null;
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
        [$drivers, $tracks, $vehicles] = $this->withTrackers($trips, $drivers, $tracks);

        return [
            'selected' => $selected?->id,
            'routes' => $trips->map(fn (Trip $t) => [
                'id' => $t->id,
                'selected' => $t->id === $selected?->id,
                'line' => $t->route_geometry ?: $t->stops->sortBy('sequence')->filter(fn ($s) => $s->lat !== null)->map(fn ($s) => [(float) $s->lat, (float) $s->lng])->values()->all(),
            ])->filter(fn ($r) => count($r['line']) > 1)->values()->all(),
            'drivers' => $drivers->map(fn (Driver $d) => [
                'name' => $d->name,
                'lat' => ($v = $vehicles->get($d->id)) ? $v->last_lat : $d->last_lat,
                'lng' => $v ? $v->last_lng : $d->last_lng,
                'online' => $v ? $v->isOnline() : $d->isOnline(),
                'battery' => $d->last_battery,
                'mock' => $this->warning($d, $tripsByDriver->get($d->id)?->vehicle),
                'temp' => $this->temperature($tripsByDriver->get($d->id)?->vehicle),
                'seen' => ($v ?? $d)->last_seen_at?->diffForHumans(),
                'trip' => $tripsByDriver->get($d->id)?->number,
                'plate' => $tripsByDriver->get($d->id)?->vehicle?->plate,
                'selected' => $selected !== null && $tripsByDriver->get($d->id)?->id === $selected->id,
                'track' => ($tracks->get($d->id) ?? collect())->map(fn ($p) => [$p->lat, $p->lng])->values()->all(),
            ])->concat($this->otherVehicles($trips, $drivers, $selected))->values()->all(),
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
