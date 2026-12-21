<?php

namespace App\Services\Routing;

use App\Enums\OrderStatus;
use App\Enums\OrderType;
use App\Enums\StopStatus;
use App\Enums\TripStatus;
use App\Models\Driver;
use App\Models\Order;
use App\Models\Trip;
use App\Models\TripRemovedOrder;
use App\Models\TripStop;
use App\Models\Vehicle;
use App\Models\Warehouse;
use App\Models\Zone;
use App\Services\Orders\OrderService;
use App\Services\Webhooks\WebhookDispatcher;
use App\Support\Geo\Geo;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Builds and maintains trips: automatic multi-vehicle planning, manual
 * edits, sequencing/ETAs and the trip lifecycle. Orders reserved by a trip
 * are "planned"; removing them puts them back into the pool ("new").
 */
class PlanningService
{
    public function __construct(
        private EngineResolver $engines,
        private OsrmClient $osrm,
        private OrderService $orders,
        private WebhookDispatcher $webhooks,
    ) {
    }

    /**
     * Distribute orders over vehicles and create one draft trip per used
     * vehicle. Returns the created trips and the orders that did not fit.
     *
     * @param  list<int>  $orderIds
     * @param  list<int>  $vehicleIds
     * @return array{trips: Collection<int, Trip>, unassigned: Collection<int, Order>, engine: string}
     */
    public function autoPlan(Carbon $date, Warehouse $warehouse, array $vehicleIds, array $orderIds, ?int $userId = null, array $attributes = [], array $driverByVehicle = []): array
    {
        if (! $warehouse->hasLocation()) {
            throw new PlanningException(__('Anbarın koordinatları təyin olunmayıb.'));
        }

        $orders = $this->plannableOrders($orderIds);
        $vehicles = Vehicle::query()->whereIn('id', $vehicleIds)->where('is_active', true)->get();
        if ($vehicles->isEmpty()) {
            throw new PlanningException(__('Ən azı bir aktiv maşın seçin.'));
        }
        $drivers = Driver::query()->where('is_active', true)->whereIn('default_vehicle_id', $vehicles->pluck('id'))->get()->keyBy('default_vehicle_id');
        foreach ($driverByVehicle as $vehicleId => $driver) {
            $drivers->put($vehicleId, $driver);
        }

        [$jobs, $groups, $noLocation] = $this->buildJobs($orders);
        if ($jobs === []) {
            throw new PlanningException(__('Koordinatı olan planlanmamış sifariş yoxdur.'));
        }

        $problem = new RoutingProblem(
            depot: [$warehouse->lat, $warehouse->lng],
            vehicles: $vehicles->map(fn (Vehicle $v) => [
                'id' => $v->id,
                'capacity_kg' => (float) $v->capacity_kg,
                'capacity_m3' => (float) $v->capacity_m3,
                'shift' => $this->shift($drivers->get($v->id)),
            ])->values()->all(),
            jobs: $jobs,
        );

        $solution = $this->engines->solve($problem);

        $trips = DB::transaction(function () use ($solution, $groups, $date, $warehouse, $vehicles, $drivers, $userId, $attributes) {
            $created = collect();
            foreach ($solution->routes as $route) {
                if ($route['steps'] === []) {
                    continue;
                }
                $vehicle = $vehicles->firstWhere('id', $route['vehicle_id']);
                $trip = $this->newTrip($date, $warehouse, $vehicle, $drivers->get($vehicle->id), $userId, $attributes);
                $trip->optimizer = $solution->engine;

                foreach ($route['steps'] as $i => $step) {
                    $this->attachGroup($trip, $groups[$step['job_id']], $i + 1);
                }

                $this->recalculate($trip, $route);
                $created->push($trip);
            }

            return $created;
        });

        $unassignedIds = collect($solution->unassigned)->flatMap(fn ($jobId) => $groups[$jobId]->pluck('id'))
            ->merge($noLocation->pluck('id'));

        return [
            'trips' => $trips,
            'unassigned' => Order::query()->whereIn('id', $unassignedIds)->get(),
            'engine' => $solution->engine,
        ];
    }

    /** Create an (empty or filled) draft trip by hand. */
    public function createTrip(Carbon $date, Warehouse $warehouse, ?Vehicle $vehicle, ?Driver $driver, array $orderIds = [], ?int $userId = null, array $attributes = []): Trip
    {
        return DB::transaction(function () use ($date, $warehouse, $vehicle, $driver, $orderIds, $userId, $attributes) {
            $trip = $this->newTrip($date, $warehouse, $vehicle, $driver, $userId, $attributes);
            if ($orderIds !== []) {
                $this->addOrders($trip, $orderIds);
            }

            return $trip;
        });
    }

    /** Append orders to a trip (as new stops, or merged into an existing stop of the same customer). */
    public function addOrders(Trip $trip, array $orderIds): Trip
    {
        $this->assertEditable($trip);

        return DB::transaction(function () use ($trip, $orderIds) {
            $orders = $this->plannableOrders($orderIds);
            $sequence = (int) $trip->stops()->max('sequence');

            foreach ($orders->groupBy('customer_id') as $customerOrders) {
                $existing = $trip->stops()->where('customer_id', $customerOrders->first()->customer_id)->first();
                $this->attachGroup($trip, $customerOrders, $existing?->sequence ?? ++$sequence, $existing);
            }

            $this->recalculate($trip);

            return $trip;
        });
    }

    /**
     * Take an order off its trip and return it to the planning pool. Every
     * removal is snapshotted ("Silinmişlər"). Once a trip is ready only
     * orders without an ERP waybill may be removed.
     */
    public function removeOrder(Order $order, ?string $note = null, ?int $userId = null): void
    {
        $trip = $order->trip;
        if ($trip === null) {
            return;
        }
        $this->assertEditable($trip);
        if ($trip->status === TripStatus::Ready && filled($order->waybill_no)) {
            throw new PlanningException(__('Sifariş ":n" üçün təhvil-təslim sənədi yaradılıb, hazır reysdən çıxarıla bilməz.', ['n' => $order->number]));
        }

        DB::transaction(function () use ($order, $trip, $note, $userId) {
            $order->loadMissing('customer');
            TripRemovedOrder::query()->create([
                'trip_id' => $trip->id,
                'order_id' => $order->id,
                'order_number' => $order->number,
                'order_type' => $order->type->value,
                'waybill_no' => $order->waybill_no,
                'customer_name' => $order->customer?->name,
                'trip_status' => $trip->status->value,
                'note' => $note,
                'removed_by' => $userId ?? auth()->id(),
            ]);

            $stopId = $order->trip_stop_id;
            $this->orders->transition($order, OrderStatus::New, ['note' => "removed from {$trip->number}"]);

            if ($stopId && ! Order::query()->where('trip_stop_id', $stopId)->exists()) {
                TripStop::query()->whereKey($stopId)->delete();
            }
            $this->renumber($trip);
            $this->recalculate($trip);
        });
    }

    /** Re-order the stops of one trip optimally (single vehicle). */
    public function optimize(Trip $trip): Trip
    {
        $this->assertEditable($trip);
        $trip->loadMissing(['warehouse', 'vehicle', 'driver', 'stops.orders']);
        if (! $trip->warehouse?->hasLocation() || $trip->stops->isEmpty()) {
            return $trip;
        }

        $jobs = [];
        foreach ($trip->stops as $stop) {
            if ($stop->lat === null) {
                continue;
            }
            $jobs[] = [
                'id' => $stop->id,
                'lat' => $stop->lat,
                'lng' => $stop->lng,
                'weight' => (float) $stop->orders->sum('total_weight_kg'),
                'volume' => (float) $stop->orders->sum('total_volume_m3'),
                'service_s' => $stop->service_minutes * 60,
                'window' => $this->window($stop->window_from, $stop->window_to),
            ];
        }

        // Capacity is not a constraint when re-sequencing an existing load.
        $problem = new RoutingProblem(
            depot: [$trip->warehouse->lat, $trip->warehouse->lng],
            vehicles: [['id' => $trip->vehicle_id ?? 0, 'capacity_kg' => 0, 'capacity_m3' => 0, 'shift' => [0, 86399]]],
            jobs: $jobs,
        );
        $solution = $this->engines->solve($problem);
        $route = $solution->routes[0] ?? null;

        DB::transaction(function () use ($trip, $route, $solution) {
            $order = collect($route['steps'] ?? [])->pluck('job_id')->merge($solution->unassigned)->values();
            $tail = $trip->stops->pluck('id')->diff($order);
            foreach ($order->merge($tail)->values() as $i => $stopId) {
                TripStop::query()->whereKey($stopId)->update(['sequence' => $i + 1]);
            }
            $trip->optimizer = $solution->engine;
            $this->recalculate($trip->fresh());
        });

        return $trip->fresh();
    }

    /**
     * Driver-side re-sequencing: the open stops of a running trip are ordered
     * again starting from the driver's current position. Finished stops keep
     * their place at the top.
     */
    public function reoptimizeFrom(Trip $trip, float $lat, float $lng): array
    {
        if (! in_array($trip->status, [TripStatus::Ready, TripStatus::InProgress], true)) {
            throw new PlanningException(__('Reys aktiv deyil.'));
        }
        $trip->loadMissing(['stops.orders']);
        $done = $trip->stops->filter(fn (TripStop $s) => $s->status->isDone());
        $open = $trip->stops->reject(fn (TripStop $s) => $s->status->isDone());

        $jobs = $open->filter(fn (TripStop $s) => $s->lat !== null)->map(fn (TripStop $s) => [
            'id' => $s->id,
            'lat' => $s->lat,
            'lng' => $s->lng,
            'weight' => 0.0,
            'volume' => 0.0,
            'service_s' => $s->service_minutes * 60,
            'window' => null,
        ])->values()->all();

        if (count($jobs) < 2) {
            return ['engine' => 'none', 'changed' => false];
        }

        $solution = $this->engines->solve(new RoutingProblem(
            depot: [$lat, $lng],
            vehicles: [['id' => $trip->vehicle_id ?? 0, 'capacity_kg' => 0, 'capacity_m3' => 0, 'shift' => [0, 86399]]],
            jobs: $jobs,
            returnToDepot: false,
        ));

        $sequence = $done->pluck('id')
            ->merge(collect($solution->routes[0]['steps'] ?? [])->pluck('job_id'))
            ->merge($solution->unassigned);
        $sequence = $sequence->merge($trip->stops->pluck('id')->diff($sequence))->values();

        DB::transaction(function () use ($trip, $sequence) {
            foreach ($sequence as $i => $stopId) {
                TripStop::query()->whereKey($stopId)->update(['sequence' => $i + 1]);
            }
            $this->recalculate($trip->fresh());
        });

        return ['engine' => $solution->engine, 'changed' => true];
    }

    /**
     * Plan by delivery zone: each zone's pool orders go to the vehicles (and
     * drivers) assigned to that zone. Orders in zones without assignments are
     * returned as unassigned.
     *
     * @param  list<int>  $orderIds
     * @return array{trips: Collection<int, Trip>, unassigned: Collection<int, Order>, engines: list<string>}
     */
    public function autoPlanByZones(Carbon $date, Warehouse $warehouse, array $orderIds, ?int $userId = null, array $attributes = []): array
    {
        $orders = Order::query()->whereIn('id', $orderIds)->get(['id', 'zone_id']);
        $zones = Zone::query()->with(['vehicles' => fn ($q) => $q->where('is_active', true), 'drivers' => fn ($q) => $q->where('is_active', true)])
            ->whereIn('id', $orders->pluck('zone_id')->filter()->unique())->get()->keyBy('id');

        $trips = collect();
        $unassigned = collect();
        $engines = [];
        $usedVehicles = [];

        foreach ($orders->groupBy('zone_id') as $zoneId => $zoneOrders) {
            $zone = $zones->get($zoneId);
            $vehicles = $zone?->vehicles->reject(fn (Vehicle $v) => in_array($v->id, $usedVehicles, true))->values() ?? collect();
            if ($vehicles->isEmpty()) {
                $unassigned = $unassigned->merge(Order::query()->whereIn('id', $zoneOrders->pluck('id'))->get());
                continue;
            }

            // Zone drivers are paired with zone vehicles: default vehicle first, then in order.
            $drivers = $zone->drivers->values();
            $byVehicle = [];
            foreach ($vehicles as $vehicle) {
                $driver = $drivers->first(fn (Driver $d) => $d->default_vehicle_id === $vehicle->id) ?? $drivers->first();
                if ($driver) {
                    $byVehicle[$vehicle->id] = $driver;
                    $drivers = $drivers->reject(fn (Driver $d) => $d->id === $driver->id)->values();
                }
            }

            try {
                $result = $this->autoPlan($date, $warehouse, $vehicles->pluck('id')->all(), $zoneOrders->pluck('id')->all(), $userId, $attributes, $byVehicle);
            } catch (PlanningException) {
                $unassigned = $unassigned->merge(Order::query()->whereIn('id', $zoneOrders->pluck('id'))->get());
                continue;
            }
            $trips = $trips->merge($result['trips']);
            $unassigned = $unassigned->merge($result['unassigned']);
            $engines[] = $result['engine'];
            $usedVehicles = [...$usedVehicles, ...$result['trips']->pluck('vehicle_id')->filter()->all()];
        }

        return ['trips' => $trips, 'unassigned' => $unassigned, 'engines' => array_values(array_unique($engines))];
    }

    /** Persist a manual stop order (list of stop ids). */
    public function reorder(Trip $trip, array $stopIds): void
    {
        $this->assertEditable($trip);
        DB::transaction(function () use ($trip, $stopIds) {
            foreach (array_values($stopIds) as $i => $id) {
                $trip->stops()->whereKey($id)->update(['sequence' => $i + 1]);
            }
            $this->renumber($trip);
            $this->recalculate($trip);
        });
    }

    /** Fix the plan: driver and vehicle become mandatory; the driver can see it. */
    public function markReady(Trip $trip): Trip
    {
        if ($trip->status !== TripStatus::Draft) {
            throw new PlanningException(__('Yalnız qaralama reys hazır edilə bilər.'));
        }
        if ($trip->driver_id === null || $trip->vehicle_id === null) {
            throw new PlanningException(__('Sürücü və maşın təyin olunmalıdır.'));
        }
        if (! $trip->stops()->exists()) {
            throw new PlanningException(__('Reysdə dayanacaq yoxdur.'));
        }

        $trip->status = TripStatus::Ready;
        $trip->dispatched_at = now();
        $trip->save();

        return $trip;
    }

    public function backToDraft(Trip $trip): Trip
    {
        if ($trip->status !== TripStatus::Ready) {
            throw new PlanningException(__('Yalnız hazır reys qaralamaya qaytarıla bilər.'));
        }
        $trip->status = TripStatus::Draft;
        $trip->save();

        return $trip;
    }

    /** Driver left the depot: orders go in transit. */
    public function start(Trip $trip, array $context = []): Trip
    {
        if ($trip->status !== TripStatus::Ready) {
            throw new PlanningException(__('Reys başlamağa hazır deyil.'));
        }
        // With WMS in use, goods must be loaded (stock shipped) before departure.
        $inWarehouse = $trip->orders()->whereIn('status', [OrderStatus::Picking->value, OrderStatus::Picked->value])->count();
        if ($inWarehouse > 0) {
            throw new PlanningException(__(':n sifarişin anbarda yığımı / yüklənməsi tamamlanmayıb.', ['n' => $inWarehouse]));
        }

        return DB::transaction(function () use ($trip, $context) {
            $trip->status = TripStatus::InProgress;
            $trip->started_at = now();
            if (isset($context['odometer_km'])) {
                $trip->start_odometer_km = $context['odometer_km'];
            }
            $trip->save();

            foreach ($trip->orders()->get() as $order) {
                foreach ($this->pathToTransit($order->status) as $step) {
                    $this->orders->transition($order, $step, ['channel' => $context['channel'] ?? 'web']);
                }
            }

            $this->webhooks->dispatch('trip.dispatched', $this->tripPayload($trip));

            return $trip;
        });
    }

    /** Close the trip once every stop has an outcome. */
    public function complete(Trip $trip, array $context = []): Trip
    {
        if ($trip->status !== TripStatus::InProgress) {
            throw new PlanningException(__('Yalnız yolda olan reys tamamlana bilər.'));
        }
        $open = $trip->stops()->whereNotIn('status', [StopStatus::Completed->value, StopStatus::Partial->value, StopStatus::Failed->value])->count();
        if ($open > 0 && empty($context['force'])) {
            throw new PlanningException(__(':n dayanacaq hələ tamamlanmayıb.', ['n' => $open]));
        }

        return DB::transaction(function () use ($trip, $context) {
            // Anything still pending at forced close counts as not delivered.
            foreach ($trip->orders()->whereIn('status', [OrderStatus::InTransit->value])->get() as $order) {
                $this->orders->transition($order, OrderStatus::Failed, ['channel' => $context['channel'] ?? 'web', 'note' => 'trip closed']);
            }
            $trip->stops()->whereIn('status', [StopStatus::Pending->value, StopStatus::Arrived->value, StopStatus::Skipped->value])
                ->update(['status' => StopStatus::Failed->value]);

            $trip->status = TripStatus::Completed;
            $trip->completed_at = now();
            if (isset($context['odometer_km'])) {
                $trip->end_odometer_km = $context['odometer_km'];
            }
            $trip->save();

            $this->webhooks->dispatch('trip.completed', $this->tripPayload($trip));

            return $trip;
        });
    }

    public function cancel(Trip $trip): void
    {
        $this->assertEditable($trip);

        DB::transaction(function () use ($trip) {
            foreach ($trip->orders()->get() as $order) {
                $this->orders->transition($order, OrderStatus::New, ['note' => "trip {$trip->number} cancelled"]);
            }
            $trip->stops()->delete();
            $trip->status = TripStatus::Cancelled;
            $this->recalculate($trip);
        });
    }

    /**
     * Totals, sequence metrics, ETAs and geometry. When $route (from the
     * optimizer) is given its timings are used; otherwise OSRM or straight
     * lines are used.
     */
    public function recalculate(Trip $trip, ?array $route = null): void
    {
        $trip->load(['warehouse', 'driver', 'stops.orders']);
        $stops = $trip->stops;
        $depot = $trip->warehouse?->hasLocation() ? [$trip->warehouse->lat, $trip->warehouse->lng] : null;

        $points = $stops->filter(fn ($s) => $s->lat !== null)->map(fn ($s) => [$s->lat, $s->lng])->values()->all();
        $osrm = $depot && $route === null ? $this->osrm->route([$depot, ...$points, $depot]) : null;

        $shiftStart = $this->shift($trip->driver)[0];
        $startAt = $trip->planned_date->copy()->startOfDay()->addSeconds($route['start_s'] ?? $shiftStart);
        $clock = $startAt->copy();
        $prev = $depot;
        $legIndex = 0;
        $totalDistance = 0;
        $byJob = collect($route['steps'] ?? [])->keyBy('job_id');

        foreach ($stops as $stop) {
            $distance = 0;
            $duration = 0;
            if ($stop->lat !== null) {
                if ($osrm) {
                    $distance = $osrm['legs'][$legIndex]['distance_m'] ?? 0;
                    $duration = $osrm['legs'][$legIndex]['duration_s'] ?? 0;
                } elseif ($prev) {
                    $distance = (int) round(Geo::distance($prev[0], $prev[1], $stop->lat, $stop->lng) * 1.35);
                    $duration = (int) round($distance / (30 / 3.6));
                }
                $legIndex++;
                $prev = [$stop->lat, $stop->lng];
            }

            $arrival = $clock->copy()->addSeconds($duration);
            if ($stop->window_from && $arrival->format('H:i:s') < $stop->window_from) {
                $arrival = $trip->planned_date->copy()->setTimeFromTimeString($stop->window_from);
            }

            $stop->forceFill([
                'distance_from_prev_m' => $distance,
                'duration_from_prev_s' => $duration,
                'planned_arrival_at' => $arrival,
                'eta_at' => $stop->eta_at ?? $arrival,
            ])->save();

            $clock = $arrival->copy()->addMinutes($stop->service_minutes);
            $totalDistance += $distance;
        }

        $returnDistance = 0;
        if ($osrm) {
            $returnDistance = $osrm['legs'][$legIndex]['distance_m'] ?? 0;
            $clock->addSeconds($osrm['legs'][$legIndex]['duration_s'] ?? 0);
        } elseif ($prev && $depot && $stops->isNotEmpty()) {
            $returnDistance = (int) round(Geo::distance($prev[0], $prev[1], $depot[0], $depot[1]) * 1.35);
            $clock->addSeconds((int) round($returnDistance / (30 / 3.6)));
        }

        $orders = $stops->flatMap->orders;
        $deliveries = $orders->reject(fn (Order $o) => $o->type === OrderType::Return);
        $trip->forceFill([
            'stops_count' => $stops->count(),
            'orders_count' => $orders->count(),
            'returns_count' => $orders->count() - $deliveries->count(),
            'total_weight_kg' => round($orders->sum('total_weight_kg'), 3),
            'total_volume_m3' => round($orders->sum('total_volume_m3'), 6),
            'total_boxes' => round($orders->sum('total_boxes'), 2),
            // Returns are collected, not sold: the trip amount covers deliveries only.
            'total_amount' => round($deliveries->sum(fn ($o) => (float) $o->total_amount), 2),
            'cod_amount' => round($orders->sum(fn ($o) => (float) $o->cod_amount), 2),
            'planned_distance_m' => $route['distance_m'] ?? ($osrm['distance_m'] ?? $totalDistance + $returnDistance),
            'planned_duration_s' => (int) $startAt->diffInSeconds($clock),
            'planned_start_at' => $startAt,
            'planned_end_at' => $clock,
            'route_geometry' => $route['geometry'] ?? $osrm['geometry'] ?? null,
        ])->save();
    }

    public function tripPayload(Trip $trip): array
    {
        $trip->loadMissing(['driver', 'vehicle', 'orders']);

        return [
            'id' => $trip->id,
            'number' => $trip->number,
            'status' => $trip->status->value,
            'planned_date' => $trip->planned_date->toDateString(),
            'driver' => $trip->driver ? ['code' => $trip->driver->code, 'name' => $trip->driver->name] : null,
            'vehicle' => $trip->vehicle ? ['plate' => $trip->vehicle->plate] : null,
            'orders' => $trip->orders->map(fn (Order $o) => [
                'id' => $o->id, 'number' => $o->number, 'source' => $o->source, 'external_id' => $o->external_id, 'status' => $o->status->value,
            ])->values()->all(),
            'started_at' => $trip->started_at?->toIso8601String(),
            'completed_at' => $trip->completed_at?->toIso8601String(),
        ];
    }

    // ---------------------------------------------------------------------

    private function newTrip(Carbon $date, Warehouse $warehouse, ?Vehicle $vehicle, ?Driver $driver, ?int $userId, array $attributes = []): Trip
    {
        $trip = new Trip(array_intersect_key($attributes, array_flip(['region_id', 'reys_no', 'notes'])) + [
            'planned_date' => $date->toDateString(),
            'warehouse_id' => $warehouse->id,
            'vehicle_id' => $vehicle?->id,
            'driver_id' => $driver?->id,
            'created_by' => $userId,
        ]);
        $trip->number = $this->nextNumber($date);
        $trip->save();

        return $trip;
    }

    private function nextNumber(Carbon $date): string
    {
        $prefix = 'R-'.$date->format('ymd').'-';
        $last = Trip::query()->where('number', 'like', $prefix.'%')->orderByDesc('number')->value('number');
        $seq = $last ? ((int) Str::afterLast($last, '-')) + 1 : 1;

        return $prefix.str_pad((string) $seq, 3, '0', STR_PAD_LEFT);
    }

    /** @return Collection<int, Order> */
    private function plannableOrders(array $orderIds): Collection
    {
        return Order::query()->with('customer')->whereIn('id', $orderIds)
            ->whereIn('status', array_map(fn ($s) => $s->value, OrderStatus::plannable()))
            // failed orders keep their old trip for history until re-planned
            ->where(fn ($q) => $q->whereNull('trip_id')->orWhere('status', OrderStatus::Failed->value))
            ->orderBy('id')
            ->lockForUpdate()
            ->get();
    }

    /**
     * One routing job per delivery point (customer + coordinates).
     *
     * @return array{0: list<array>, 1: array<int, Collection<int, Order>>, 2: Collection<int, Order>}
     */
    private function buildJobs(Collection $orders): array
    {
        $jobs = [];
        $groups = [];
        $noLocation = collect();
        $id = 0;

        foreach ($orders->groupBy(fn (Order $o) => $o->customer_id.'|'.implode(',', $o->point() ?? ['-'])) as $group) {
            $first = $group->first();
            $point = $first->point();
            if ($point === null) {
                $noLocation = $noLocation->merge($group);
                continue;
            }

            $customer = $first->customer;
            $jobs[] = [
                'id' => ++$id,
                'lat' => $point[0],
                'lng' => $point[1],
                'weight' => (float) $group->sum('total_weight_kg'),
                'volume' => (float) $group->sum('total_volume_m3'),
                'service_s' => (int) ($customer->service_minutes ?? 10) * 60,
                'window' => $this->window($first->window_from ?? $customer->window_from, $first->window_to ?? $customer->window_to),
            ];
            $groups[$id] = $group;
        }

        return [$jobs, $groups, $noLocation];
    }

    private function attachGroup(Trip $trip, Collection $orders, int $sequence, ?TripStop $stop = null): TripStop
    {
        $first = $orders->first();
        $point = $first->point();
        $customer = $first->customer;

        $stop ??= TripStop::query()->create([
            'trip_id' => $trip->id,
            'sequence' => $sequence,
            'customer_id' => $first->customer_id,
            'lat' => $point[0] ?? null,
            'lng' => $point[1] ?? null,
            'service_minutes' => $customer->service_minutes ?? 10,
            'window_from' => $first->window_from ?? $customer->window_from,
            'window_to' => $first->window_to ?? $customer->window_to,
        ]);

        foreach ($orders as $order) {
            if ($order->status === OrderStatus::Failed) {
                $this->orders->transition($order, OrderStatus::New, ['note' => 're-dispatch']);
            }
            $this->orders->transition($order, OrderStatus::Planned, ['note' => $trip->number]);
            $order->forceFill(['trip_id' => $trip->id, 'trip_stop_id' => $stop->id])->save();
        }

        return $stop;
    }

    private function renumber(Trip $trip): void
    {
        foreach ($trip->stops()->get() as $i => $stop) {
            if ($stop->sequence !== $i + 1) {
                $stop->update(['sequence' => $i + 1]);
            }
        }
    }

    /** @return list<OrderStatus> steps needed to reach in_transit */
    private function pathToTransit(OrderStatus $status): array
    {
        return match ($status) {
            OrderStatus::Planned, OrderStatus::Loaded => [OrderStatus::InTransit],
            OrderStatus::Picked => [OrderStatus::Loaded, OrderStatus::InTransit],
            OrderStatus::Picking => [OrderStatus::Picked, OrderStatus::Loaded, OrderStatus::InTransit],
            default => [],
        };
    }

    /** @return array{0: int, 1: int} */
    private function shift(?Driver $driver): array
    {
        $toSeconds = fn (?string $t, string $default) => (int) Carbon::parse($t ?? $default)->secondsSinceMidnight();

        return [$toSeconds($driver?->shift_start, '08:00'), $toSeconds($driver?->shift_end, '19:00')];
    }

    private function window(?string $from, ?string $to): ?array
    {
        if ($from === null && $to === null) {
            return null;
        }
        $f = $from ? (int) Carbon::parse($from)->secondsSinceMidnight() : 0;
        $t = $to ? (int) Carbon::parse($to)->secondsSinceMidnight() : 86399;

        return $t > $f ? [$f, $t] : null;
    }

    private function assertEditable(Trip $trip): void
    {
        if (! $trip->status->isEditable()) {
            throw new PlanningException(__('Reys ":n" artıq dəyişdirilə bilməz (:s).', ['n' => $trip->number, 's' => $trip->status->getLabel()]));
        }
    }
}
