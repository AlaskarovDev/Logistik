<?php

namespace App\Filament\App\Pages;

use App\Enums\StopStatus;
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

class LiveTracking extends Page
{
    protected string $view = 'filament.app.pages.live-tracking';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedSignal;

    protected static string|UnitEnum|null $navigationGroup = 'Əməliyyatlar';

    protected static ?int $navigationSort = 25;

    public bool $showTracks = true;

    public static function getNavigationLabel(): string
    {
        return __('Canlı izləmə');
    }

    public function getTitle(): string
    {
        return __('Canlı izləmə');
    }

    public static function canAccess(): bool
    {
        return Gate::allows('tracking.view');
    }

    public function activeTrips(): Collection
    {
        return Trip::query()->with(['driver', 'vehicle', 'stops.customer'])
            ->whereIn('status', [TripStatus::Ready->value, TripStatus::InProgress->value])
            ->whereDate('planned_date', '>=', today()->subDay())
            ->orderBy('number')->get();
    }

    public function refresh(): void
    {
        $this->dispatch('live-map', data: $this->mapData());
    }

    public function mapData(): array
    {
        $trips = $this->activeTrips();
        $drivers = Driver::query()->whereNotNull('last_lat')->where('last_seen_at', '>=', now()->subDay())->get();
        $tripsByDriver = $trips->keyBy('driver_id');

        $tracks = $this->showTracks && $drivers->isNotEmpty()
            ? GpsPing::query()->whereIn('driver_id', $drivers->pluck('id'))->where('recorded_at', '>=', now()->subHours(3))
                ->orderBy('recorded_at')->get(['driver_id', 'lat', 'lng'])->groupBy('driver_id')
            : collect();

        return [
            'drivers' => $drivers->map(fn (Driver $d) => [
                'name' => $d->name,
                'lat' => $d->last_lat,
                'lng' => $d->last_lng,
                'online' => $d->isOnline(),
                'battery' => $d->last_battery,
                'seen' => $d->last_seen_at?->diffForHumans(),
                'trip' => $tripsByDriver->get($d->id)?->number,
                'track' => ($tracks->get($d->id) ?? collect())->map(fn ($p) => [$p->lat, $p->lng])->values()->all(),
            ])->values()->all(),
            'stops' => $trips->flatMap(fn (Trip $t) => $t->stops->filter(fn ($s) => $s->lat !== null)->map(fn ($s) => [
                'lat' => $s->lat, 'lng' => $s->lng, 'seq' => $s->sequence, 'trip' => $t->number, 'name' => $s->customer?->name,
                'color' => match ($s->status) {
                    StopStatus::Completed => '#16a34a', StopStatus::Partial => '#d97706', StopStatus::Failed => '#dc2626', default => '#2563eb',
                },
            ]))->values()->all(),
        ];
    }
}
