<?php

namespace App\Filament\App\Pages;

use App\Enums\TripStatus;
use App\Filament\App\Resources\Trips\TripResource;
use App\Filament\App\Resources\VehicleModels\VehicleModelResource;
use App\Filament\App\Resources\Vehicles\VehicleResource;
use App\Models\Trip;
use App\Models\VehicleModel;
use App\Models\Wms\PickList;
use App\Support\Rms\LoadPlan;
use BackedEnum;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Url;
use UnitEnum;

/**
 * Load planner of one trip: vehicle list, side and top views of the cargo
 * space, estimated axle loads, loading timeline and the cargo manifest.
 * Read-only: the plan is derived from orders + vehicle capacity (LoadPlan).
 */
class LoadPlanBoard extends Page
{
    protected string $view = 'filament.app.pages.load-plan';

    protected static ?string $slug = 'load-plan';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedCube;

    protected static string|UnitEnum|null $navigationGroup = 'Əməliyyatlar';

    protected static ?int $navigationSort = 27;

    #[Url(as: 'trip')]
    public ?int $tripId = null;

    /** lifo | balanced */
    #[Url(as: 'mode')]
    public string $mode = LoadPlan::MODE_LIFO;

    /** all | loaded | staged | remaining */
    public string $manifestTab = 'all';

    /** all | active | loading */
    public string $vehicleTab = 'all';

    public string $vehicleSearch = '';

    public static function getNavigationLabel(): string
    {
        return __('Yükləmə planı');
    }

    public function getTitle(): string
    {
        return __('Yükləmə planı');
    }

    /** The page draws its own header (breadcrumbs, title, actions). */
    public function getHeading(): string
    {
        return '';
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
        $this->mode = $this->mode === LoadPlan::MODE_BALANCED ? LoadPlan::MODE_BALANCED : LoadPlan::MODE_LIFO;
    }

    public function selectTrip(int $id): void
    {
        $this->tripId = $id;
    }

    /** "Optimallaşdır": switch between stop order (LIFO) and the axle-balanced layout. */
    public function toggleMode(): void
    {
        $this->mode = $this->mode === LoadPlan::MODE_BALANCED ? LoadPlan::MODE_LIFO : LoadPlan::MODE_BALANCED;
    }

    public function setManifestTab(string $tab): void
    {
        $this->manifestTab = in_array($tab, ['all', 'loaded', 'staged', 'remaining'], true) ? $tab : 'all';
    }

    public function setVehicleTab(string $tab): void
    {
        $this->vehicleTab = in_array($tab, ['all', 'active', 'loading'], true) ? $tab : 'all';
    }

    /** Today's (and tomorrow's) trips that still have goods to load or carry. */
    public function trips(): Collection
    {
        return Trip::query()->with(['vehicle', 'driver', 'stops.orders.customer'])
            ->whereIn('status', [TripStatus::Draft->value, TripStatus::Ready->value, TripStatus::InProgress->value])
            ->whereDate('planned_date', '>=', today())
            ->whereDate('planned_date', '<=', today()->addDay())
            ->orderBy('planned_date')->orderBy('number')->get();
    }

    /**
     * Left column: one card per trip with its vehicle, a stage and the fill rate.
     *
     * @return Collection<int, array{trip: Trip, stage: string, fill: int}>
     */
    public function vehicleCards(Collection $trips): Collection
    {
        return $trips->map(function (Trip $t) {
            $model = $this->vehicleModel($t);
            $plan = LoadPlan::build($t, kind: $model?->kind);
            $stage = match (true) {
                $t->status === TripStatus::InProgress => 'active',
                $plan['counts']['loaded'] + $plan['counts']['staged'] > 0 => 'loading',
                default => 'waiting',
            };

            return ['trip' => $t, 'stage' => $stage, 'fill' => $plan['fill'], 'kind' => $plan['kind'], 'photo' => ($model?->isMarked() ? $model->photoUrl() : null) ?? asset(LoadPlan::ART[$plan['kind']]['image'])];
        })->values();
    }

    /** The cards left after the tab and the search box. */
    public function filterCards(Collection $cards): Collection
    {
        $q = mb_strtolower(trim($this->vehicleSearch));

        return $cards
            ->when($this->vehicleTab !== 'all', fn (Collection $c) => $c->where('stage', $this->vehicleTab))
            ->when($q !== '', fn (Collection $c) => $c->filter(fn ($card) => str_contains(mb_strtolower(implode(' ', [
                $card['trip']->vehicle?->plate, $card['trip']->number, $card['trip']->driver?->name,
            ])), $q)))
            ->values();
    }

    public function trip(): ?Trip
    {
        return $this->tripId
            ? Trip::query()->with(['vehicle', 'driver', 'warehouse', 'stops.customer', 'stops.orders.customer'])->find($this->tripId)
            : null;
    }

    public function plan(?Trip $trip): ?array
    {
        if (! $trip) {
            return null;
        }
        // A company photo of the vehicle model (cargo space marked on it) replaces the built-in image.
        $model = $this->vehicleModel($trip);
        $plan = LoadPlan::build($trip, $this->mode, $model?->kind);
        $plan['photo'] = asset($plan['art']['image']);
        $plan['ratio'] = $plan['art']['ratio'];
        $plan['custom_photo'] = false;

        $art = $model?->art(array_keys($plan['art']['axles']), $plan['art']['axles']);
        if ($art) {
            $plan['photo'] = $model->photoUrl();
            $plan['ratio'] = $art['ratio'];
            $plan['custom_photo'] = true;
            $plan['art'] = ['box' => $art['box'], 'axles' => $art['axles']];
        }

        return $plan;
    }

    /** @var Collection<string, VehicleModel>|null The company's vehicle models, loaded once per request. */
    private ?Collection $models = null;

    public function vehicleModel(Trip $trip): ?VehicleModel
    {
        $v = $trip->vehicle;
        if (! $v || blank($v->brand) || blank($v->model)) {
            return null;
        }
        $this->models ??= VehicleModel::keyed();

        return $this->models->get(VehicleModel::key($v->brand, $v->model));
    }

    /** Link to upload a photo for this vehicle's model (or mark the one already uploaded). */
    public function modelPhotoUrl(Trip $trip): ?string
    {
        $v = $trip->vehicle;
        if (! $v || blank($v->brand) || blank($v->model)) {
            return null;
        }
        $model = VehicleModel::query()->whereRaw('lower(brand) = ?', [mb_strtolower(trim($v->brand))])
            ->whereRaw('lower(model) = ?', [mb_strtolower(trim($v->model))])->first();
        if ($model) {
            return VehicleModelResource::canEdit($model) ? VehicleModelResource::getUrl('edit', ['record' => $model]) : null;
        }

        return VehicleModelResource::canCreate() ? VehicleModelResource::getUrl('create', ['brand' => $v->brand, 'model' => $v->model]) : null;
    }

    /** Latest pick list of the trip (WMS), for the loading timeline. */
    public function pickList(Trip $trip): ?PickList
    {
        return PickList::query()->where('trip_id', $trip->id)->whereNot('status', 'cancelled')->latest('id')->first();
    }

    public function manifest(array $plan): Collection
    {
        $state = ['loaded' => 'loaded', 'staged' => 'picked', 'remaining' => 'planned'][$this->manifestTab] ?? null;

        return collect($plan['orders'])->when($state, fn (Collection $c) => $c->where('state', $state))->values();
    }

    public function tripUrl(Trip $trip): string
    {
        return TripResource::getUrl('view', ['record' => $trip]);
    }

    public function vehicleEditUrl(Trip $trip): ?string
    {
        return $trip->vehicle && VehicleResource::canEdit($trip->vehicle) ? VehicleResource::getUrl('edit', ['record' => $trip->vehicle]) : null;
    }

    public function vehicleCreateUrl(): ?string
    {
        return VehicleResource::canCreate() ? VehicleResource::getUrl('create') : null;
    }
}
