<?php

namespace App\Filament\App\Pages;

use App\Enums\OrderStatus;
use App\Enums\OrderType;
use App\Enums\TripStatus;
use App\Filament\App\Resources\Trips\TripResource;
use App\Models\Driver;
use App\Models\DriverAbsence;
use App\Models\Order;
use App\Models\Region;
use App\Models\Trip;
use App\Models\Vehicle;
use App\Models\VehicleModel;
use App\Models\Warehouse;
use App\Models\Zone;
use App\Services\Routing\PlanningException;
use App\Services\Routing\PlanningService;
use App\Support\Rms\LoadPlan;
use BackedEnum;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Renderless;
use Livewire\Attributes\Url;
use UnitEnum;

/**
 * Loading operation ("Yükləmə əməliyyatı", the legacy portal's manual "Yeni Qrup
 * Yarat"): pick vehicles on the left, drop pool orders onto them (each shown as its
 * real image filling up with pallets) and save one trip per vehicle as draft or ready. Client state lives in Alpine
 * (public/js/qsl-group-builder.js); this class serves data and saves.
 */
class GroupBuilder extends Page
{
    protected string $view = 'filament.app.pages.group-builder';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedSquaresPlus;

    protected static string|UnitEnum|null $navigationGroup = 'Əməliyyatlar';

    protected static ?int $navigationSort = 6;

    protected static ?string $slug = 'group-builder';

    /** Append to this existing draft/ready trip instead of creating new ones. */
    #[Url(as: 'add_to')]
    #[Locked]
    public ?int $addTo = null;

    public static function getNavigationLabel(): string
    {
        return __('Yükləmə əməliyyatı');
    }

    public function getTitle(): string
    {
        return $this->target() ? __('Qrupa sifariş əlavə et: :n', ['n' => $this->target()->number]) : __('Yükləmə əməliyyatı');
    }

    /** No page header: the work area starts at the top (the title stays in the browser tab and menu). */
    public function getHeading(): string
    {
        return '';
    }

    public function getSubheading(): ?string
    {
        return null;
    }

    public static function canAccess(): bool
    {
        return Gate::allows('trips.plan');
    }

    public function mount(): void
    {
        if ($this->addTo !== null && $this->target() === null) {
            $this->addTo = null;
        }
    }

    public function target(): ?Trip
    {
        static $cache = [];
        if ($this->addTo === null) {
            return null;
        }

        return $cache[$this->addTo] ??= Trip::query()->with(['vehicle', 'driver', 'region'])->whereKey($this->addTo)
            ->whereIn('status', [TripStatus::Draft->value, TripStatus::Ready->value])->first();
    }

    /** Static data for the Alpine component. */
    public function bootData(): array
    {
        $target = $this->target();
        $default = $target?->region ?? Region::defaultFor(auth()->user());

        return [
            'regions' => Region::query()->active()->get(['id', 'code', 'name', 'color', 'warehouse_id'])->all(),
            'zones' => Zone::query()->where('is_active', true)->orderBy('name')->get(['id', 'name', 'color'])->all(),
            'vehicles' => $this->vehicles(),
            'drivers' => Driver::query()->with(['absences' => fn ($q) => $q->whereDate('date_to', '>=', today()->subMonth()->toDateString())])
                ->where('is_active', true)->orderBy('name')
                ->get(['id', 'code', 'name', 'region_id', 'default_vehicle_id'])
                ->map(fn (Driver $d) => $d->only(['id', 'code', 'name', 'region_id', 'default_vehicle_id']) + [
                    'away' => $d->absences->map(fn (DriverAbsence $a) => [$a->date_from->toDateString(), $a->date_to->toDateString(), $a->describe()])->all(),
                ])->all(),
            'defaults' => [
                'region_id' => $default?->id,
                'date' => ($target?->planned_date ?? today())->toDateString(),
                'reys_no' => $target?->reys_no ?? 1,
                'driver_id' => $target?->driver_id,
                'vehicle_ids' => $target?->vehicle_id ? [$target->vehicle_id] : [],
            ],
            'target' => $target ? ['id' => $target->id, 'number' => $target->number, 'vehicle_id' => $target->vehicle_id, 'driver_id' => $target->driver_id] : null,
            'warehouse' => ($w = $this->warehouseFor($default?->id)) && $w->hasLocation() ? [$w->lat, $w->lng, $w->name] : null,
        ];
    }

    /**
     * Active vehicles with how they are drawn (real image, cargo space, pallet grid)
     * and their default driver, for the vehicle list and the loading cards.
     */
    private function vehicles(): array
    {
        $models = VehicleModel::keyed();
        $drivers = Driver::query()->where('is_active', true)->whereNotNull('default_vehicle_id')->orderBy('id')
            ->get(['id', 'name', 'default_vehicle_id'])->unique('default_vehicle_id')->keyBy('default_vehicle_id');

        return Vehicle::query()->where('is_active', true)->orderBy('plate')->get()
            ->map(function (Vehicle $v) use ($models, $drivers) {
                $look = LoadPlan::look($v, $models->get(VehicleModel::key($v->brand, $v->model)));

                return [
                    'id' => $v->id, 'plate' => $v->plate, 'region_id' => $v->region_id,
                    'name' => trim(($v->brand ?? '').' '.($v->model ?? '')) ?: ($v->name ?: $v->type?->getLabel()),
                    'kg' => (float) $v->capacity_kg, 'm3' => (float) $v->capacity_m3,
                    'driver' => $drivers->get($v->id)?->name,
                    'image' => $look['image'], 'ratio' => $look['ratio'], 'box' => $look['box'],
                    'rows' => $look['rows'], 'cols' => $look['cols'],
                ];
            })->all();
    }

    /**
     * Pool orders for the filters (orders not on any trip, or failed and due
     * for re-delivery).
     */
    #[Renderless]
    public function loadOrders(array $f): array
    {
        abort_unless(static::canAccess(), 403);

        $like = fn (?string $v) => '%'.trim((string) $v).'%';

        $orders = Order::query()->with(['customer', 'zone'])
            ->whereIn('status', [OrderStatus::New->value, OrderStatus::Failed->value])
            ->when($f['region_id'] ?? null, fn (Builder $query, $id) => $query->where('region_id', $id))
            ->when($f['date_from'] ?? null, fn (Builder $query, $d) => $query->whereDate('order_date', '>=', $d))
            ->when($f['date_to'] ?? null, fn (Builder $query, $d) => $query->whereDate('order_date', '<=', $d))
            ->when(($f['type'] ?? '') === 'return', fn (Builder $query) => $query->where('type', OrderType::Return->value))
            ->when(($f['type'] ?? '') === 'delivery', fn (Builder $query) => $query->where('type', '!=', OrderType::Return->value))
            ->when($f['zone_id'] ?? null, fn (Builder $query, $id) => $query->where('zone_id', $id))
            ->when(filled($f['salesman'] ?? null), fn (Builder $query) => $query->where('salesman_code', 'like', $like($f['salesman'])))
            ->when(filled($f['document'] ?? null), fn (Builder $query) => $query->where(fn (Builder $query) => $query
                ->where('number', 'like', $like($f['document']))->orWhere('waybill_no', 'like', $like($f['document']))))
            ->when(filled($f['customer'] ?? null), fn (Builder $query) => $query->whereHas('customer', fn (Builder $query) => $query
                ->where('name', 'like', $like($f['customer']))->orWhere('code', 'like', $like($f['customer']))))
            ->when(filled($f['district'] ?? null), fn (Builder $query) => $query->whereHas('customer', fn (Builder $query) => $query
                ->where('district', 'like', $like($f['district']))))
            ->when($f['visit_day'] ?? null, fn (Builder $query, $day) => $query->whereHas('customer', fn (Builder $query) => $query
                ->whereJsonContains('delivery_days', (int) $day)))
            ->orderBy('order_date')->orderBy('id')
            ->limit(2000)
            ->get();

        return $orders->map(function (Order $o) {
            $point = $o->point();

            return [
                'id' => $o->id,
                'type' => $o->type === OrderType::Return ? 'return' : 'delivery',
                'number' => $o->number,
                'waybill' => $o->waybill_no,
                'date' => $o->order_date?->format('d.m.Y'),
                'customer' => $o->customer?->name,
                'customer_code' => $o->customer?->code,
                'salesman' => $o->salesman_code,
                'district' => $o->customer?->district,
                'zone' => $o->zone?->name,
                'color' => $o->zone?->color ?? '#64748b',
                'visit' => collect($o->customer?->delivery_days ?? [])->sort()->implode(''),
                'kg' => round($o->total_weight_kg, 2),
                'm3' => round($o->total_volume_m3, 3),
                'boxes' => round($o->total_boxes, 1),
                'amount' => (float) $o->total_amount,
                'retry' => $o->status === OrderStatus::Failed,
                'lat' => $point[0] ?? null,
                'lng' => $point[1] ?? null,
            ];
        })->all();
    }

    /** Lines of one order for the detail modal. */
    #[Renderless]
    public function orderLines(int $orderId): array
    {
        abort_unless(static::canAccess(), 403);
        $order = Order::query()->with(['lines', 'customer'])->findOrFail($orderId);

        return [
            'number' => $order->number,
            'customer' => $order->customer?->name,
            'address' => $order->ship_to_address ?? $order->customer?->address,
            'lines' => $order->lines->map(fn ($l) => [
                'sku' => $l->sku, 'name' => $l->name, 'unit' => $l->unit, 'qty' => $l->quantity,
                'boxes' => $l->boxes, 'kg' => $l->weight_kg, 'amount' => $l->amount,
            ])->all(),
        ];
    }

    /**
     * Save the groups. $groups = [{vehicle_id, driver_id, order_ids: []}, ...];
     * each becomes a trip. With $ready the trips are marked ready.
     */
    #[Renderless]
    public function save(array $header, array $groups, bool $ready, PlanningService $planning): ?string
    {
        abort_unless(static::canAccess(), 403);
        if ($ready) {
            abort_unless(Gate::allows('trips.dispatch'), 403);
        }

        $groups = collect($groups)
            ->map(fn ($g) => [
                'vehicle_id' => isset($g['vehicle_id']) ? (int) $g['vehicle_id'] : null,
                'driver_id' => isset($g['driver_id']) ? (int) $g['driver_id'] : null,
                'order_ids' => array_values(array_unique(array_map('intval', $g['order_ids'] ?? []))),
            ]);

        if ($groups->sum(fn ($g) => count($g['order_ids'])) === 0) {
            return $this->fail(__('Heç bir sifariş seçilməyib.'));
        }
        if ($groups->count() > 1 && $groups->contains(fn ($g) => $g['order_ids'] === [])) {
            return $this->fail(__('Hər seçilmiş maşına ən azı bir sifariş əlavə edin və ya boş maşını çıxarın.'));
        }

        if ($target = $this->target()) {
            try {
                $planning->addOrders($target, $groups->flatMap(fn ($g) => $g['order_ids'])->all());
            } catch (PlanningException $e) {
                return $this->fail($e->getMessage());
            }
            Notification::make()->success()->title(__('Sifarişlər :n qrupuna əlavə edildi', ['n' => $target->number]))->send();

            return TripResource::getUrl('view', ['record' => $target]);
        }

        $regionId = isset($header['region_id']) ? (int) $header['region_id'] : null;
        $region = $regionId ? Region::query()->find($regionId) : null;
        $warehouse = $this->warehouseFor($region?->id);
        if ($warehouse === null) {
            return $this->fail(__('Aktiv anbar yoxdur.'));
        }
        $date = Carbon::parse($header['date'] ?? today());
        $attributes = [
            'region_id' => $region?->id,
            'reys_no' => max(1, min(20, (int) ($header['reys_no'] ?? 1))),
            'notes' => filled($header['notes'] ?? null) ? mb_substr((string) $header['notes'], 0, 2000) : null,
        ];
        $defaultDriver = isset($header['driver_id']) ? (int) $header['driver_id'] : null;

        $trips = collect();
        $warnings = [];
        try {
            DB::transaction(function () use ($groups, $planning, $date, $warehouse, $attributes, $defaultDriver, &$trips) {
                foreach ($groups as $group) {
                    if ($group['order_ids'] === []) {
                        continue;
                    }
                    $vehicle = $group['vehicle_id'] ? Vehicle::query()->where('is_active', true)->find($group['vehicle_id']) : null;
                    $driverId = $group['driver_id'] ?: $defaultDriver;
                    $driver = $driverId ? Driver::query()->where('is_active', true)->find($driverId) : null;
                    $driver ??= $vehicle ? Driver::query()->where('is_active', true)->availableOn($date)->where('default_vehicle_id', $vehicle->id)->first() : null;

                    $trip = $planning->createTrip($date, $warehouse, $vehicle, $driver, $group['order_ids'], auth()->id(), $attributes);
                    if ($trip->orders()->count() !== count($group['order_ids'])) {
                        throw new PlanningException(__('Bəzi sifarişlər artıq başqa qrupdadır. Siyahını yeniləyin.'));
                    }
                    $planning->optimize($trip);
                    $trips->push($trip->fresh('driver'));
                }
            });
        } catch (PlanningException $e) {
            return $this->fail($e->getMessage());
        }

        $notes = $trips->map(fn (Trip $t) => $planning->absenceWarning($t->driver, $t->planned_date))->filter()->unique()->values()->all();
        if ($ready) {
            foreach ($trips as $trip) {
                try {
                    $planning->markReady($trip);
                } catch (PlanningException $e) {
                    $warnings[] = "{$trip->number}: {$e->getMessage()}";
                }
            }
        }

        Notification::make()
            ->title(trans_choice(':count qrup yaradıldı|:count qrup yaradıldı', $trips->count(), ['count' => $trips->count()]).': '.$trips->pluck('number')->implode(', '))
            ->body(implode(' ', [...$notes, ...($warnings ? [__('Qaralama olaraq qaldı:').' '.implode('; ', $warnings)] : [])]) ?: null)
            ->{$warnings || $notes ? 'warning' : 'success'}()
            ->persistent()
            ->send();

        return $trips->count() === 1
            ? TripResource::getUrl('view', ['record' => $trips->first()])
            : TripResource::getUrl('index');
    }

    private function warehouseFor(?int $regionId): ?Warehouse
    {
        $id = $regionId ? Region::query()->whereKey($regionId)->value('warehouse_id') : null;

        return ($id ? Warehouse::query()->find($id) : null)
            ?? Warehouse::query()->where('is_active', true)->orderBy('id')->first();
    }

    private function fail(string $message): ?string
    {
        Notification::make()->danger()->title($message)->send();

        return null;
    }
}
