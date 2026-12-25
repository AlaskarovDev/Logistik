<?php

namespace App\Filament\App\Pages;

use App\Enums\OrderStatus;
use App\Enums\TripStatus;
use App\Filament\App\Resources\Trips\TripResource;
use App\Models\Driver;
use App\Models\Order;
use App\Models\Trip;
use App\Models\Vehicle;
use App\Models\Warehouse;
use App\Services\Routing\PlanningException;
use App\Services\Routing\PlanningService;
use BackedEnum;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Computed;
use UnitEnum;

class PlanningBoard extends Page
{
    protected string $view = 'filament.app.pages.planning-board';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedMap;

    protected static string|UnitEnum|null $navigationGroup = 'Əməliyyatlar';

    protected static ?int $navigationSort = 5;

    public string $date = '';

    public ?int $warehouseId = null;

    /** @var list<int> */
    public array $selectedOrders = [];

    /** @var list<int> */
    public array $selectedVehicles = [];

    /** How many times the same vehicle may be loaded that day. */
    public int $tripsPerVehicle = 1;

    public ?int $manualVehicleId = null;

    public ?int $manualDriverId = null;

    public string $search = '';

    public static function getNavigationLabel(): string
    {
        return __('Planlama lövhəsi');
    }

    public function getTitle(): string
    {
        return __('Planlama lövhəsi');
    }

    public static function canAccess(): bool
    {
        return Gate::allows('trips.plan');
    }

    public function mount(): void
    {
        $this->date = now()->addDay()->toDateString();
        $this->warehouseId = Warehouse::query()->where('is_active', true)->orderBy('id')->value('id');
        $this->selectedVehicles = $this->vehicles->pluck('id')->all();
    }

    public function updated(string $property): void
    {
        if (in_array($property, ['date', 'warehouseId'], true)) {
            $this->selectedOrders = [];
            $this->selectedVehicles = $this->vehicles->pluck('id')->all();
        }
        $this->dispatchMap();
    }

    #[Computed]
    public function warehouses(): Collection
    {
        return Warehouse::query()->where('is_active', true)->orderBy('name')->get();
    }

    #[Computed]
    public function warehouse(): ?Warehouse
    {
        return $this->warehouses->firstWhere('id', $this->warehouseId);
    }

    #[Computed]
    public function vehicles(): Collection
    {
        return Vehicle::query()->where('is_active', true)
            ->where(fn ($q) => $q->whereNull('warehouse_id')->orWhere('warehouse_id', $this->warehouseId))
            ->orderBy('plate')->get();
    }

    #[Computed]
    public function driverOptions(): array
    {
        return Driver::optionsFor(Carbon::parse($this->date));
    }

    /** Orders that can still be planned for the selected day and depot. */
    #[Computed]
    public function pool(): Collection
    {
        return Order::query()->with(['customer', 'zone'])
            ->whereIn('status', [OrderStatus::New->value, OrderStatus::Failed->value])
            ->where(fn ($q) => $q->whereDate('delivery_date', '<=', $this->date)->orWhereNull('delivery_date'))
            ->where(fn ($q) => $q->whereNull('warehouse_id')->orWhere('warehouse_id', $this->warehouseId))
            ->when($this->search !== '', fn ($q) => $q->where(fn ($q) => $q
                ->where('number', 'like', "%{$this->search}%")
                ->orWhereHas('customer', fn ($c) => $c->where('name', 'like', "%{$this->search}%")->orWhere('code', 'like', "%{$this->search}%"))))
            ->orderBy('zone_id')->orderBy('id')
            ->limit(1000)
            ->get();
    }

    #[Computed]
    public function trips(): Collection
    {
        return Trip::query()->with(['vehicle', 'driver', 'stops.customer'])
            ->whereDate('planned_date', $this->date)
            ->where('warehouse_id', $this->warehouseId)
            ->whereNot('status', TripStatus::Cancelled->value)
            ->orderBy('number')->get();
    }

    public function toggleOrder(int $orderId): void
    {
        $this->selectedOrders = in_array($orderId, $this->selectedOrders, true)
            ? array_values(array_diff($this->selectedOrders, [$orderId]))
            : [...$this->selectedOrders, $orderId];
        $this->dispatchMap();
    }

    public function toggleAllOrders(): void
    {
        $all = $this->pool->pluck('id')->all();
        $this->selectedOrders = count($this->selectedOrders) === count($all) ? [] : $all;
        $this->dispatchMap();
    }

    public function selectZone(?int $zoneId): void
    {
        $this->selectedOrders = $this->pool->where('zone_id', $zoneId)->pluck('id')->all();
        $this->dispatchMap();
    }

    public function autoPlan(PlanningService $planning): void
    {
        $orderIds = $this->selectedOrders ?: $this->pool->pluck('id')->all();

        try {
            $result = $planning->autoPlan(Carbon::parse($this->date), $this->warehouse, $this->selectedVehicles, $orderIds, auth()->id(), tripsPerVehicle: $this->tripsPerVehicle);
        } catch (PlanningException $e) {
            Notification::make()->danger()->title($e->getMessage())->send();

            return;
        }

        Notification::make()
            ->title(__(':t reys yaradıldı (:engine)', ['t' => $result['trips']->count(), 'engine' => $result['engine'] === 'vroom' ? 'VROOM' : __('evristik')]))
            ->body($result['unassigned']->isEmpty()
                ? __('Bütün sifarişlər planlandı.')
                : __(':n sifariş yerləşmədi (tutum, vaxt pəncərəsi və ya koordinat yoxdur): :list', [
                    'n' => $result['unassigned']->count(),
                    'list' => $result['unassigned']->take(10)->pluck('number')->implode(', '),
                ]))
            ->{$result['unassigned']->isEmpty() ? 'success' : 'warning'}()
            ->persistent()
            ->send();

        $this->resetSelection();
    }

    /** Each zone's orders go to the vehicles / drivers assigned to that zone. */
    public function autoPlanByZones(PlanningService $planning): void
    {
        $orderIds = $this->selectedOrders ?: $this->pool->pluck('id')->all();

        try {
            $result = $planning->autoPlanByZones(Carbon::parse($this->date), $this->warehouse, $orderIds, auth()->id(), tripsPerVehicle: $this->tripsPerVehicle);
        } catch (PlanningException $e) {
            Notification::make()->danger()->title($e->getMessage())->send();

            return;
        }

        Notification::make()
            ->title(__(':t reys yaradıldı (zonalar üzrə)', ['t' => $result['trips']->count()]))
            ->body($result['unassigned']->isEmpty()
                ? __('Bütün sifarişlər planlandı.')
                : __(':n sifariş yerləşmədi (zonaya maşın təyin olunmayıb, tutum və ya koordinat yoxdur): :list', [
                    'n' => $result['unassigned']->count(),
                    'list' => $result['unassigned']->take(10)->pluck('number')->implode(', '),
                ]))
            ->{$result['trips']->isEmpty() ? 'danger' : ($result['unassigned']->isEmpty() ? 'success' : 'warning')}()
            ->persistent()
            ->send();

        $this->resetSelection();
    }

    public function createManualTrip(PlanningService $planning): void
    {
        if ($this->selectedOrders === []) {
            Notification::make()->warning()->title(__('Sifariş seçin'))->send();

            return;
        }

        $driver = $this->manualDriverId ? Driver::find($this->manualDriverId) : null;
        $trip = $planning->createTrip(
            Carbon::parse($this->date),
            $this->warehouse,
            $this->manualVehicleId ? Vehicle::find($this->manualVehicleId) : null,
            $driver,
            $this->selectedOrders,
            auth()->id(),
        );
        $planning->optimize($trip);

        $warning = $planning->absenceWarning($driver, $trip->planned_date);
        Notification::make()->title(__('Reys :n yaradıldı', ['n' => $trip->number]))->body($warning)->{$warning ? 'warning' : 'success'}()->send();
        $this->resetSelection();
    }

    public function addToTrip(int $tripId, PlanningService $planning): void
    {
        $trip = $this->trips->firstWhere('id', $tripId);
        if ($trip === null || $this->selectedOrders === []) {
            return;
        }

        try {
            $planning->addOrders($trip, $this->selectedOrders);
            Notification::make()->success()->title(__('Sifarişlər :n reysinə əlavə edildi', ['n' => $trip->number]))->send();
        } catch (PlanningException $e) {
            Notification::make()->danger()->title($e->getMessage())->send();
        }

        $this->resetSelection();
    }

    public function tripUrl(Trip $trip): string
    {
        return TripResource::getUrl('view', ['record' => $trip]);
    }

    /** Data for the Leaflet map. */
    public function mapData(): array
    {
        $palette = ['#2563eb', '#16a34a', '#dc2626', '#9333ea', '#ea580c', '#0891b2', '#ca8a04', '#db2777', '#4f46e5', '#059669'];

        return [
            'depot' => $this->warehouse?->hasLocation() ? [$this->warehouse->lat, $this->warehouse->lng, $this->warehouse->name] : null,
            'orders' => $this->pool->map(function (Order $o) {
                $p = $o->point();

                return $p ? [
                    'id' => $o->id,
                    'lat' => $p[0],
                    'lng' => $p[1],
                    'label' => "{$o->number} · {$o->customer->name}",
                    'kg' => round($o->total_weight_kg, 1),
                    'color' => $o->zone?->color ?? '#64748b',
                    'selected' => in_array($o->id, $this->selectedOrders, true),
                ] : null;
            })->filter()->values()->all(),
            'trips' => $this->trips->values()->map(fn (Trip $t, int $i) => [
                'number' => $t->number,
                'color' => $palette[$i % count($palette)],
                'line' => $t->route_geometry ?: $t->stops->filter(fn ($s) => $s->lat)->map(fn ($s) => [$s->lat, $s->lng])->values()->all(),
                'stops' => $t->stops->filter(fn ($s) => $s->lat)->map(fn ($s) => [$s->lat, $s->lng, $s->sequence, $s->customer?->name])->values()->all(),
            ])->all(),
        ];
    }

    private function resetSelection(): void
    {
        $this->selectedOrders = [];
        unset($this->pool, $this->trips);
        $this->dispatchMap();
    }

    private function dispatchMap(): void
    {
        unset($this->pool, $this->trips, $this->warehouse);
        $this->dispatch('planning-map', data: $this->mapData());
    }
}
