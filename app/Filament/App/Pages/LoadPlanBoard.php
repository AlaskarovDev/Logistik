<?php

namespace App\Filament\App\Pages;

use App\Enums\TripStatus;
use App\Models\Trip;
use App\Support\Rms\LoadPlan;
use BackedEnum;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Url;
use UnitEnum;

/** Visual LIFO load plan of one trip (read-only, derived from orders + vehicle capacity). */
class LoadPlanBoard extends Page
{
    protected string $view = 'filament.app.pages.load-plan';

    protected static ?string $slug = 'load-plan';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedCube;

    protected static string|UnitEnum|null $navigationGroup = 'Əməliyyatlar';

    protected static ?int $navigationSort = 27;

    #[Url(as: 'trip')]
    public ?int $tripId = null;

    public static function getNavigationLabel(): string
    {
        return __('Yükləmə planı');
    }

    public function getTitle(): string
    {
        return __('Yükləmə planı');
    }

    public static function canAccess(): bool
    {
        return Gate::allows('trips.view');
    }

    public function mount(): void
    {
        if (! $this->tripId || ! $this->trip()) {
            $this->tripId = $this->trips()->first()?->id;
        }
    }

    /** Today's (and tomorrow's) trips that still have goods to load or carry. */
    public function trips(): Collection
    {
        return Trip::query()->with(['vehicle', 'driver'])
            ->whereIn('status', [TripStatus::Draft->value, TripStatus::Ready->value, TripStatus::InProgress->value])
            ->whereDate('planned_date', '>=', today())
            ->whereDate('planned_date', '<=', today()->addDay())
            ->orderBy('planned_date')->orderBy('number')->get();
    }

    public function trip(): ?Trip
    {
        return $this->tripId
            ? Trip::query()->with(['vehicle', 'driver', 'warehouse', 'stops.customer', 'stops.orders.customer'])->find($this->tripId)
            : null;
    }

    public function plan(?Trip $trip): ?array
    {
        return $trip ? LoadPlan::build($trip) : null;
    }
}
