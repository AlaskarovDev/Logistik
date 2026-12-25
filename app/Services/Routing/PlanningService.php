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
use App\Services\Costs\TripEconomics;
use App\Services\Costs\TripExpenseFeed;
use App\Services\Messaging\CustomerNotifier;
use App\Services\Orders\OrderService;
use App\Services\Webhooks\WebhookDispatcher;
use App\Services\Wms\ReturnsService;
use App\Support\EventClock;
use App\Support\Geo\Geo;
use App\Support\Tenancy\CurrentTenant;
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
        private CurrentTenant $current,
        private ReturnsService $returns,
        private CustomerNotifier $notifier,
        private TripExpenseFeed $expenses,
    ) {
    }

    /**
     * Distribute orders over vehicles and create one draft trip per used
     * vehicle. Returns the created trips and the orders that did not fit.
     * With $tripsPerVehicle > 1 what did not fit is loaded onto the same
     * vehicles again after they are back at the depot. A vehicle that already
     * has a trip that day starts after it.
     *
     * @param  list<int>  $orderIds
     * @param  list<int>  $vehicleIds
     * @return array{trips: Collection<int, Trip>, unassigned: Collection<int, Order>, engine: string}
     */
    public function autoPlan(Carbon $date, Warehouse $warehouse, array $vehicleIds, array $orderIds, ?int $userId = null, array $attributes = [], array $driverByVehicle = [], int $tripsPerVehicle = 1): array
    {
        if (! $warehouse->hasLocation()) {
            throw new PlanningException(__('Anbarın koordinatları təyin olunmayıb.'));
        }

        $orders = $this->plannableOrders($orderIds);
        $vehicles = Vehicle::query()->whereIn('id', $vehicleIds)->where('is_active', true)->get();
        if ($vehicles->isEmpty()) {
            throw new PlanningException(__('Ən azı bir aktiv maşın seçin.'));
        }
        $drivers = Driver::query()->where('is_active', true)->availableOn($date)->whereIn('default_vehicle_id', $vehicles->pluck('id'))->get()->keyBy('default_vehicle_id');
        foreach ($driverByVehicle as $vehicleId => $driver) {
            $drivers->put($vehicleId, $driver);
        }

        [$jobs, $groups, $noLocation] = $this->buildJobs($orders);
        if ($jobs === []) {
            throw new PlanningException(__('Koordinatı olan planlanmamış sifariş yoxdur.'));
        }

        // Earlier trips of the day decide when a vehicle (and its driver) is free and the next "reys" number.
        $state = $vehicles->mapWithKeys(fn (Vehicle $v) => [$v->id => $this->dayState($date, $v->id, $drivers->get($v->id)?->id)])->all();
        $trips = collect();
        $engine = 'heuristic';

        for ($round = 1; $round <= max(1, min(5, $tripsPerVehicle)) && $jobs !== []; $round++) {
            $available = $vehicles->map(function (Vehicle $v) use ($drivers, $state) {
                $driver = $drivers->get($v->id);
                [$from, $to] = $this->shift($driver);
                $from = max($from, $state[$v->id]['free_at']);

                return $from >= $to ? null : [
                    'id' => $v->id,
                    'capacity_kg' => (float) $v->capacity_kg,
                    'capacity_m3' => (float) $v->capacity_m3,
                    'capacity_pallets' => (float) $v->capacity_pallets,
                    'cold' => (bool) $v->is_refrigerated,
                    'shift' => [$from, $to],
                    'break' => $this->breakWindow($driver, $from, $to),
                ];
            })->filter()->values()->all();
            if ($available === []) {
                break;
            }

            $solution = $this->engines->solve(new RoutingProblem(
                depot: [$warehouse->lat, $warehouse->lng],
                vehicles: $available,
                jobs: array_values($jobs),
            ));
            $engine = $solution->engine;

            $created = DB::transaction(function () use ($solution, $groups, $date, $warehouse, $vehicles, $drivers, $userId, $attributes, $state) {
                $created = collect();
                foreach ($solution->routes as $route) {
                    if ($route['steps'] === []) {
                        continue;
                    }
                    $vehicle = $vehicles->firstWhere('id', $route['vehicle_id']);
                    $trip = $this->newTrip($date, $warehouse, $vehicle, $drivers->get($vehicle->id), $userId,
                        ['reys_no' => $state[$vehicle->id]['reys_no']] + $attributes);
                    $trip->optimizer = $solution->engine;

                    foreach ($route['steps'] as $i => $step) {
                        $this->attachGroup($trip, $groups[$step['job_id']], $i + 1);
                    }

                    $this->recalculate($trip, $route);
                    $created->push($trip);
                }

                return $created;
            });
            if ($created->isEmpty()) {
                break;
            }

            foreach ($solution->routes as $route) {
                if ($route['steps'] !== []) {
                    $state[$route['vehicle_id']]['free_at'] = $route['end_s'] + $this->reloadSeconds();
                    $state[$route['vehicle_id']]['reys_no']++;
                }
            }
            $trips = $trips->merge($created);
            $jobs = array_filter($jobs, fn (array $job) => in_array($job['id'], $solution->unassigned, true));
        }

        $unassignedIds = collect($jobs)->flatMap(fn (array $job) => $groups[$job['id']]->pluck('id'))
            ->merge($noLocation->pluck('id'));

        return [
            'trips' => $trips,
            'unassigned' => Order::query()->whereIn('id', $unassignedIds)->get(),
            'engine' => $engine,
        ];
    }

    /** Create an (empty or filled) draft trip by hand. */
    public function createTrip(Carbon $date, Warehouse $warehouse, ?Vehicle $vehicle, ?Driver $driver, array $orderIds = [], ?int $userId = null, array $attributes = []): Trip
    {
        return DB::transaction(function () use ($date, $warehouse, $vehicle, $driver, $orderIds, $userId, $attributes) {
            $attributes['reys_no'] ??= $this->dayState($date, $vehicle?->id, $driver?->id)['reys_no'];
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
            if ($trip->status === TripStatus::Ready) {
                $this->assertReadiness($trip); // the plan was already approved: keep it valid
            }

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

        // The load is already decided, so capacity (0 = unlimited) is no constraint here.
        $jobs = [];
        foreach ($trip->stops as $stop) {
            if ($stop->lat === null) {
                continue;
            }
            $jobs[] = [
                'id' => $stop->id,
                'lat' => $stop->lat,
                'lng' => $stop->lng,
                'weight' => 0.0,
                'volume' => 0.0,
                'service_s' => $stop->service_minutes * 60,
                'window' => $this->window($stop->window_from, $stop->window_to),
            ];
        }
        if ($jobs === []) {
            return $trip;
        }

        $solve = fn (array $jobs) => $this->engines->solve(new RoutingProblem(
            depot: [$trip->warehouse->lat, $trip->warehouse->lng],
            vehicles: [['id' => $trip->vehicle_id ?? 0, 'capacity_kg' => 0, 'capacity_m3' => 0, 'shift' => [min($this->startSeconds($trip), 86398), 86399]]],
            jobs: $jobs,
        ));
        $solution = $solve($jobs);
        if ($solution->unassigned !== []) {
            // Some time windows cannot be met any more: still give the shortest order for all stops.
            $solution = $solve(array_map(fn (array $job) => ['window' => null] + $job, $jobs));
        }
        $route = $solution->routes[0] ?? null;

        DB::transaction(function () use ($trip, $route, $solution) {
            $order = collect($route['steps'] ?? [])->pluck('job_id');
            $tail = $trip->stops->pluck('id')->diff($order); // keeps the current order
            foreach ($order->merge($tail)->values() as $i => $stopId) {
                TripStop::query()->whereKey($stopId)->update(['sequence' => $i + 1]);
            }
            $trip = $trip->fresh();
            $trip->optimizer = $solution->engine; // saved by recalculate()
            $this->recalculate($trip);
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
            ->merge(collect($solution->routes[0]['steps'] ?? [])->pluck('job_id'));
        $sequence = $sequence->merge($trip->stops->pluck('id')->diff($sequence))->values();

        DB::transaction(function () use ($trip, $sequence, $lat, $lng) {
            foreach ($sequence as $i => $stopId) {
                TripStop::query()->whereKey($stopId)->update(['sequence' => $i + 1]);
            }
            $trip = $trip->fresh();
            $this->recalculate($trip);
            $this->refreshLiveEtas($trip, [$lat, $lng]);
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
    public function autoPlanByZones(Carbon $date, Warehouse $warehouse, array $orderIds, ?int $userId = null, array $attributes = [], int $tripsPerVehicle = 1): array
    {
        $orders = Order::query()->whereIn('id', $orderIds)->get(['id', 'zone_id']);
        $zones = Zone::query()->with(['vehicles' => fn ($q) => $q->where('is_active', true), 'drivers' => fn ($q) => $q->where('is_active', true)->availableOn($date)])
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
                $result = $this->autoPlan($date, $warehouse, $vehicles->pluck('id')->all(), $zoneOrders->pluck('id')->all(), $userId, $attributes, $byVehicle, $tripsPerVehicle);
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
        $this->assertReadiness($trip);

        $trip->status = TripStatus::Ready;
        $trip->dispatched_at = now();
        $trip->save();

        return $trip;
    }

    /**
     * What makes the trip unfit to be dispatched: expired documents, too much
     * load, goods needing a cold vehicle, or a vehicle / driver already busy
     * with the same "reys" that day. Empty = fine.
     *
     * @return list<string>
     */
    public function readinessIssues(Trip $trip): array
    {
        $trip->load(['vehicle', 'driver', 'stops.orders']);
        $tenant = $this->current->getOrFail();
        $issues = [];
        $vehicle = $trip->vehicle;
        $driver = $trip->driver;
        $day = $trip->planned_date->copy()->startOfDay();

        if ($tenant->setting('planning.check_documents', true)) {
            foreach ([
                [__('Sürücülük vəsiqəsi'), $driver?->license_expires_at, $driver?->name],
                [__('Sığorta'), $vehicle?->insurance_expires_at, $vehicle?->plate],
                [__('Texniki baxış'), $vehicle?->inspection_expires_at, $vehicle?->plate],
            ] as [$document, $expires, $subject]) {
                if ($expires && $expires->lt($day)) {
                    $issues[] = __(':doc bitib: :who (:date)', ['doc' => $document, 'who' => $subject, 'date' => $expires->format('d.m.Y')]);
                }
            }
        }

        if ($vehicle && $tenant->setting('planning.check_capacity', true)) {
            $factor = 1 + max(0, (float) $tenant->setting('planning.overload_tolerance_pct', 0)) / 100;
            $peak = $this->peakLoad($trip);
            foreach ([
                [__('Çəki'), $peak['kg'], (float) $vehicle->capacity_kg, 'kq'],
                [__('Həcm'), $peak['m3'], (float) $vehicle->capacity_m3, 'm³'],
                [__('Palet'), $peak['pallets'], (float) $vehicle->capacity_pallets, ''],
            ] as [$label, $load, $limit, $unit]) {
                if ($limit > 0 && $load > $limit * $factor + 0.001) {
                    $issues[] = trim(__(':label tutumu aşılıb: :load / :limit :unit', [
                        'label' => $label, 'load' => round($load, 2), 'limit' => round($limit, 2), 'unit' => $unit,
                    ]));
                }
            }
        }
        if ($vehicle && ! $vehicle->is_refrigerated && $trip->stops->flatMap->orders->contains(fn (Order $o) => $o->requires_cold)) {
            $issues[] = __('Soyuducu tələb edən mal var, maşın isə soyuducu deyil.');
        }

        $busy = Trip::query()->whereKeyNot($trip->id)->whereDate('planned_date', $day->toDateString())
            ->where('reys_no', $trip->reys_no ?? 1)
            ->whereIn('status', [TripStatus::Ready->value, TripStatus::InProgress->value])
            ->where(fn ($q) => $q
                ->when($vehicle, fn ($q) => $q->orWhere('vehicle_id', $vehicle->id))
                ->when($driver, fn ($q) => $q->orWhere('driver_id', $driver->id))
                ->when(! $vehicle && ! $driver, fn ($q) => $q->whereRaw('1 = 0')))
            ->orderBy('id')->first();
        if ($busy) {
            $issues[] = __('Bu gün :n reys № ilə :trip reysi artıq :what üçün təyin olunub. Reys nömrəsini dəyişin və ya başqasını seçin.', [
                'n' => $trip->reys_no ?? 1, 'trip' => $busy->number,
                'what' => $vehicle && $busy->vehicle_id === $vehicle->id ? $vehicle->plate : $driver?->name,
            ]);
        }

        return $issues;
    }

    /** @return list<string> things worth knowing that do not block the trip */
    public function readinessWarnings(Trip $trip): array
    {
        $trip->loadMissing(['stops.orders.customer', 'driver']);
        $absence = array_values(array_filter([$this->absenceWarning($trip->driver, $trip->planned_date)]));
        $customers = $trip->stops->flatMap->orders->map->customer->filter(fn ($c) => $c && (float) $c->credit_limit > 0)->unique('id');
        if ($customers->isEmpty()) {
            return $absence;
        }
        // Goods on credit that are ordered or on the way and not delivered yet.
        $open = Order::query()->whereIn('customer_id', $customers->pluck('id'))->where('payment_method', 'credit')
            ->where('type', OrderType::Delivery->value)
            ->whereNotIn('status', [OrderStatus::Delivered->value, OrderStatus::PartiallyDelivered->value, OrderStatus::Returned->value, OrderStatus::Cancelled->value])
            ->groupBy('customer_id')->selectRaw('customer_id, SUM(total_amount) AS amount')->pluck('amount', 'customer_id');

        return [...$absence, ...$customers->filter(fn ($c) => (float) ($open[$c->id] ?? 0) > (float) $c->credit_limit)
            ->map(fn ($c) => __(':c: açıq kredit sifarişləri :a, limit :l', [
                'c' => $c->name, 'a' => number_format((float) $open[$c->id], 2), 'l' => number_format((float) $c->credit_limit, 2),
            ]))->values()->all()];
    }

    /** A driver chosen by hand although on leave that day: allowed, but the planner must know. */
    public function absenceWarning(?Driver $driver, Carbon $date): ?string
    {
        $absence = $driver?->absenceOn($date);

        return $absence ? __(':d həmin gün işdə deyil (:a).', ['d' => $driver->name, 'a' => $absence->describe()]) : null;
    }

    /**
     * The fullest moment of the trip: deliveries leave the vehicle stop by
     * stop while collected goods come aboard.
     *
     * @return array{kg: float, m3: float, pallets: float}
     */
    public function peakLoad(Trip $trip, ?Collection $stops = null): array
    {
        $stops ??= $trip->loadMissing('stops.orders')->stops;
        $orders = $stops->flatMap->orders;
        $peak = [];
        foreach (['kg' => 'total_weight_kg', 'm3' => 'total_volume_m3', 'pallets' => 'total_pallets'] as $key => $column) {
            $load = (float) $orders->reject(fn (Order $o) => $o->type->isCollected())->sum($column);
            $max = $load;
            foreach ($stops as $stop) {
                foreach ($stop->orders as $order) {
                    $load += ($order->type->isCollected() ? 1 : -1) * (float) $order->{$column};
                }
                $max = max($max, $load);
            }
            $peak[$key] = $max;
        }

        return $peak;
    }

    public function assertReadiness(Trip $trip): void
    {
        if ($issues = $this->readinessIssues($trip)) {
            throw new PlanningException(implode(' ', $issues));
        }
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
            $trip->state_at_ms = EventClock::next($trip->state_at_ms);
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
            $this->notifier->tripStarted($trip);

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
            $trip->state_at_ms = EventClock::next($trip->state_at_ms);
            if (isset($context['odometer_km'])) {
                $trip->end_odometer_km = $context['odometer_km'];
            }
            $trip->save();

            $this->returns->receiveFromTrip($trip);
            app(TripEconomics::class)->snapshot($trip);
            $this->expenses->payFixed($trip);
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
     * optimizer, with one step per stop in stop order) is given its timings
     * are used; otherwise OSRM or straight lines are used.
     */
    public function recalculate(Trip $trip, ?array $route = null): void
    {
        $trip->load(['warehouse', 'driver', 'stops.orders']);
        $stops = $trip->stops;
        $depot = $trip->warehouse?->hasLocation() ? [$trip->warehouse->lat, $trip->warehouse->lng] : null;

        $points = $stops->filter(fn ($s) => $s->lat !== null)->map(fn ($s) => [$s->lat, $s->lng])->values()->all();
        $osrm = $depot && $route === null ? $this->osrm->route([$depot, ...$points, $depot]) : null;

        $midnight = $trip->planned_date->copy()->startOfDay();
        $startAt = $midnight->copy()->addSeconds($route['start_s'] ?? $this->startSeconds($trip));
        $clock = $startAt->copy();
        $break = $route === null ? $this->breakWindow($trip->driver, (int) $midnight->diffInSeconds($startAt), 86399) : null;
        $prev = $depot;
        $legIndex = 0;
        $totalDistance = 0;
        $steps = $route !== null && count($route['steps']) === $stops->count() ? array_values($route['steps']) : null;

        foreach ($stops->values() as $index => $stop) {
            $distance = 0;
            $duration = 0;
            if ($steps !== null) {
                $distance = max(0, $steps[$index]['distance_m']);
                $duration = $steps[$index]['duration_s'];
                $prev = [$stop->lat, $stop->lng];
            } elseif ($stop->lat !== null) {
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

            $arrival = $steps !== null
                ? $midnight->copy()->addSeconds($steps[$index]['arrival_s'] + ($steps[$index]['wait_s'] ?? 0))
                : $clock->copy()->addSeconds($duration);
            if ($stop->window_from && $arrival->format('H:i:s') < $stop->window_from) {
                $arrival = $trip->planned_date->copy()->setTimeFromTimeString($stop->window_from);
            }

            $stop->forceFill([
                'distance_from_prev_m' => $distance,
                'duration_from_prev_s' => $duration,
                'planned_arrival_at' => $arrival,
                // Finished stops keep the ETA the customer last saw.
                'eta_at' => $stop->status->isDone() ? ($stop->eta_at ?? $arrival) : $arrival,
            ])->save();

            $clock = $arrival->copy()->addMinutes($stop->service_minutes);
            if ($break !== null && $clock->gte($midnight->copy()->addSeconds($break[0]))) {
                $clock->addSeconds($break[2]);
                $break = null;
            }
            $totalDistance += $distance;
        }

        $returnDistance = 0;
        if ($steps !== null) {
            $clock = $midnight->copy()->addSeconds($route['end_s']);
        } elseif ($osrm) {
            $returnDistance = $osrm['legs'][$legIndex]['distance_m'] ?? 0;
            $clock->addSeconds($osrm['legs'][$legIndex]['duration_s'] ?? 0);
        } elseif ($prev && $depot && $stops->isNotEmpty()) {
            $returnDistance = (int) round(Geo::distance($prev[0], $prev[1], $depot[0], $depot[1]) * 1.35);
            $clock->addSeconds((int) round($returnDistance / (30 / 3.6)));
        }

        $orders = $stops->flatMap->orders;
        $deliveries = $orders->reject(fn (Order $o) => $o->type === OrderType::Return);
        $collected = $orders->filter(fn (Order $o) => $o->type->isCollected());
        $peak = $this->peakLoad($trip, $stops);
        $trip->forceFill([
            'peak_weight_kg' => round($peak['kg'], 3),
            'peak_volume_m3' => round($peak['m3'], 6),
            'stops_count' => $stops->count(),
            'orders_count' => $orders->count(),
            'returns_count' => $orders->count() - $deliveries->count(),
            'total_weight_kg' => round($orders->sum('total_weight_kg'), 3),
            'total_volume_m3' => round($orders->sum('total_volume_m3'), 6),
            'total_boxes' => round($orders->sum('total_boxes'), 2),
            // Collected goods take the place of delivered ones.
            'total_pallets' => round(max($orders->sum('total_pallets') - $collected->sum('total_pallets'), $collected->sum('total_pallets')), 2),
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

    /** ETAs of the open stops of a running trip, counted from where the driver is now. */
    public function refreshLiveEtas(Trip $trip, array $from): void
    {
        $clock = now();
        $first = true;
        foreach ($trip->stops()->get() as $stop) {
            if ($stop->status->isDone()) {
                continue;
            }
            $seconds = $stop->duration_from_prev_s;
            if ($first && $stop->lat !== null) {
                $seconds = $this->osrm->route([$from, [$stop->lat, $stop->lng]])['duration_s']
                    ?? (int) round(Geo::distance($from[0], $from[1], $stop->lat, $stop->lng) * 1.35 / (30 / 3.6));
            }
            $first = false;
            $clock = $clock->copy()->addSeconds($seconds);
            if ($stop->window_from && $clock->isSameDay($trip->planned_date) && $clock->format('H:i:s') < $stop->window_from) {
                $clock = $trip->planned_date->copy()->setTimeFromTimeString($stop->window_from);
            }
            $stop->forceFill(['eta_at' => $clock])->save();
            $clock = $clock->copy()->addMinutes($stop->service_minutes);
        }
    }

    public const TRIP_PAYLOAD_RELATIONS = ['driver', 'vehicle', 'orders', 'expenses', 'fuelLogs'];

    /** @param  bool  $loaded  the relations above were just loaded (lists); otherwise they are read again */
    public function tripPayload(Trip $trip, bool $loaded = false): array
    {
        if (! $loaded) {
            $trip->load(self::TRIP_PAYLOAD_RELATIONS); // a panel list may have loaded them earlier with a few columns only
        }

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
            'km' => (float) ($trip->economics['km'] ?? round($trip->planned_distance_m / 1000, 1)),
            'plate' => $trip->vehicle?->plate,
            'at_ms' => $trip->state_at_ms ?? $trip->updated_at->getTimestampMs(),
            'expenses' => $this->expenses->for($trip),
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
            [$in, $out] = $group->partition(fn (Order $o) => $o->type->isCollected());
            $jobs[] = [
                'id' => ++$id,
                'lat' => $point[0],
                'lng' => $point[1],
                'weight' => (float) $out->sum('total_weight_kg'),
                'volume' => (float) $out->sum('total_volume_m3'),
                'pallets' => (float) $out->sum('total_pallets'),
                'pickup_weight' => (float) $in->sum('total_weight_kg'),
                'pickup_volume' => (float) $in->sum('total_volume_m3'),
                'pickup_pallets' => (float) $in->sum('total_pallets'),
                'cold' => $group->contains(fn (Order $o) => $o->requires_cold),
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
            // Set before the transition, so that the event already names the trip.
            $order->forceFill(['trip_id' => $trip->id, 'trip_stop_id' => $stop->id])->save();
            $this->orders->transition($order, OrderStatus::Planned, ['note' => $trip->number]);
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

    /** Departure of a trip in seconds since midnight: the shift start, or later when an earlier "reys" is still out. */
    private function startSeconds(Trip $trip): int
    {
        return max($this->shift($trip->driver)[0], $this->dayState($trip->planned_date, $trip->vehicle_id, $trip->driver_id, $trip)['free_at']);
    }

    /**
     * When the vehicle / driver is free again that day and the next free "reys"
     * number. For an existing trip only the trips with a lower number count.
     *
     * @return array{free_at: int, reys_no: int}
     */
    private function dayState(Carbon $date, ?int $vehicleId, ?int $driverId, ?Trip $for = null): array
    {
        if ($vehicleId === null && $driverId === null) {
            return ['free_at' => 0, 'reys_no' => 1];
        }

        $trips = Trip::query()->whereDate('planned_date', $date->toDateString())->whereNot('status', TripStatus::Cancelled->value)
            ->where(fn ($q) => $q
                ->when($vehicleId, fn ($q) => $q->orWhere('vehicle_id', $vehicleId))
                ->when($driverId, fn ($q) => $q->orWhere('driver_id', $driverId)))
            ->when($for, fn ($q) => $q->whereKeyNot($for->id)->where('reys_no', '<', $for->reys_no ?? 1))
            ->get(['id', 'reys_no', 'planned_end_at', 'completed_at']);
        $end = $trips->map(fn (Trip $t) => $t->completed_at ?? $t->planned_end_at)->filter()->max();
        $midnight = $date->copy()->startOfDay();

        return [
            'free_at' => $end ? max(0, (int) $midnight->diffInSeconds($end, false)) + $this->reloadSeconds() : 0,
            'reys_no' => min(20, (int) $trips->max('reys_no') + 1),
        ];
    }

    private function reloadSeconds(): int
    {
        return max(0, (int) $this->current->getOrFail()->setting('planning.reload_minutes', 30)) * 60;
    }

    /** @return array{0: int, 1: int, 2: int}|null earliest and latest start, length (seconds) */
    private function breakWindow(?Driver $driver, int $from, int $to): ?array
    {
        if (! $driver?->break_minutes || ! $driver->break_from) {
            return null;
        }
        $start = (int) Carbon::parse($driver->break_from)->secondsSinceMidnight();
        $length = $driver->break_minutes * 60;
        $latest = $driver->break_to ? max($start, (int) Carbon::parse($driver->break_to)->secondsSinceMidnight() - $length) : $start + 3600;

        // Already over when this trip leaves, or after the shift.
        return $latest < $from || $start + $length > $to ? null : [max($start, $from), $latest, $length];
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
