<?php

namespace App\Http\Controllers\Mobile;

use App\Enums\ReasonKind;
use App\Enums\TripStatus;
use App\Http\Controllers\Controller;
use App\Models\Driver;
use App\Models\GpsPing;
use App\Models\Order;
use App\Models\Reason;
use App\Models\Trip;
use App\Models\TripStop;
use App\Models\VehicleInspection;
use App\Enums\OrderStatus;
use App\Enums\OrderType;
use App\Services\Delivery\DeliveryException;
use App\Services\Delivery\DeliveryService;
use App\Services\Routing\PlanningException;
use App\Services\Routing\PlanningService;
use App\Support\ClientTime;
use App\Support\Geo\Geo;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Gate;

/** Driver app endpoints. The authenticated driver only ever sees own trips. */
class DriverController extends Controller
{
    public function __construct(private DeliveryService $delivery, private PlanningService $planning)
    {
    }

    private function driver(Request $request): Driver
    {
        return $request->attributes->get('driver');
    }

    /**
     * Trips of the day (and unfinished earlier ones), or the history for a
     * date range (?from=&to=, at most 62 days).
     */
    public function trips(Request $request): JsonResponse
    {
        $request->validate([
            'date' => ['nullable', 'date'],
            'from' => ['nullable', 'date', 'required_with:to'],
            'to' => ['nullable', 'date', 'after_or_equal:from'],
        ]);
        $date = Carbon::parse($request->query('date', today()->toDateString()));
        $history = $request->filled('from');

        $trips = Trip::query()->with(['vehicle', 'warehouse', 'region'])
            ->where('driver_id', $this->driver($request)->id)
            ->when($history, fn ($q) => $q->whereDate('planned_date', '>=', $request->query('from'))
                ->whereDate('planned_date', '<=', min(Carbon::parse($request->query('to', $request->query('from'))), Carbon::parse($request->query('from'))->addDays(62))->toDateString()))
            ->when(! $history, fn ($q) => $q->where(fn ($q) => $q->whereDate('planned_date', $date)
                ->orWhere(fn ($q) => $q->where('status', TripStatus::InProgress->value)->whereDate('planned_date', '<', $date))))
            ->whereIn('status', [TripStatus::Ready->value, TripStatus::InProgress->value, TripStatus::Completed->value])
            ->orderBy('planned_date', $history ? 'desc' : 'asc')->orderBy('number')
            ->get();

        $driver = $this->driver($request);

        return response()->json(['data' => $trips->map(fn (Trip $t) => $this->tripSummary($t) + $this->inspectionFlags($t, $driver))]);
    }

    public function trip(Request $request, Trip $trip): JsonResponse
    {
        $this->authorizeTrip($request, $trip);
        $trip->load(['vehicle', 'warehouse', 'region', 'stops.customer', 'stops.orders.lines']);

        return response()->json(['data' => $this->tripSummary($trip) + $this->inspectionFlags($trip, $this->driver($request)) + [
            'depot' => $trip->warehouse?->hasLocation() ? ['lat' => $trip->warehouse->lat, 'lng' => $trip->warehouse->lng, 'name' => $trip->warehouse->name] : null,
            'route' => $trip->route_geometry,
            'stops' => $trip->stops->map(fn (TripStop $s) => $this->stopPayload($s))->values(),
        ]]);
    }

    public function start(Request $request, Trip $trip): JsonResponse
    {
        $this->authorizeTrip($request, $trip);
        $data = $request->validate(['odometer_km' => ['nullable', 'integer', 'min:0']]);

        if ($trip->status === TripStatus::InProgress) {
            return $this->trip($request, $trip); // idempotent
        }

        try {
            $this->planning->start($trip, ['channel' => 'mobile'] + $data);
        } catch (PlanningException $e) {
            return $this->error(409, 'cannot_start', $e->getMessage());
        }

        return $this->trip($request, $trip->fresh());
    }

    public function finish(Request $request, Trip $trip): JsonResponse
    {
        $this->authorizeTrip($request, $trip);
        $data = $request->validate([
            'odometer_km' => ['nullable', 'integer', 'min:0'],
            'force' => ['nullable', 'boolean'],
        ]);

        if ($trip->status === TripStatus::Completed) {
            return $this->trip($request, $trip);
        }

        try {
            $this->planning->complete($trip, ['channel' => 'mobile'] + $data);
        } catch (PlanningException $e) {
            return $this->error(409, 'cannot_finish', $e->getMessage());
        }

        return $this->trip($request, $trip->fresh());
    }

    public function arrive(Request $request, TripStop $stop): JsonResponse
    {
        $data = $request->validate([
            'lat' => ['nullable', 'numeric', 'between:-90,90'],
            'lng' => ['nullable', 'numeric', 'between:-180,180'],
            'occurred_at' => ['nullable', 'date'],
        ]);

        return $this->guard(fn () => $this->stopPayload($this->delivery->arrive($stop, $this->driver($request), $data)->load(['customer', 'orders.lines'])));
    }

    /**
     * Report the outcome of a stop. Multipart: "payload" is a JSON string,
     * "signature" an image and "photos[]" up to 5 images.
     */
    public function complete(Request $request, TripStop $stop): JsonResponse
    {
        $request->validate([
            'payload' => ['required', 'json'],
            'signature' => ['nullable', 'image', 'mimes:png,jpg,jpeg', 'max:1024'],
            'photos' => ['nullable', 'array', 'max:5'],
            'photos.*' => ['image', 'mimes:jpg,jpeg,png,webp', 'max:6144'],
        ]);

        $payload = validator(json_decode($request->input('payload'), true) ?? [], [
            'client_uuid' => ['required', 'uuid'],
            'orders' => ['required', 'array', 'min:1'],
            'orders.*.order_id' => ['required', 'integer'],
            'orders.*.outcome' => ['required', 'in:delivered,partial,failed'],
            'orders.*.reason_code' => ['nullable', 'string', 'max:30'],
            'orders.*.note' => ['nullable', 'string', 'max:500'],
            'orders.*.lines' => ['nullable', 'array'],
            'orders.*.lines.*.line_id' => ['required', 'integer'],
            'orders.*.lines.*.delivered_qty' => ['required', 'numeric', 'min:0'],
            'orders.*.lines.*.reason_code' => ['nullable', 'string', 'max:30'],
            'recipient_name' => ['nullable', 'string', 'max:120'],
            'note' => ['nullable', 'string', 'max:1000'],
            'lat' => ['nullable', 'numeric', 'between:-90,90'],
            'lng' => ['nullable', 'numeric', 'between:-180,180'],
            'accuracy' => ['nullable', 'numeric', 'min:0'],
            'occurred_at' => ['nullable', 'date', 'before_or_equal:+5 minutes'],
            'payment' => ['nullable', 'array'],
            'payment.amount' => ['required_with:payment', 'numeric', 'min:0'],
            'payment.method' => ['required_with:payment', 'in:cash,card,transfer'],
            'payment.reference' => ['nullable', 'string', 'max:100'],
        ])->validate();

        return $this->guard(function () use ($request, $stop, $payload) {
            $pod = $this->delivery->complete($stop, $this->driver($request), $payload, $request->file('signature'), $request->file('photos', []));

            return ['pod_id' => $pod->id, 'stop' => $this->stopPayload($stop->fresh()->load(['customer', 'orders.lines']))];
        });
    }

    public function skip(Request $request, TripStop $stop): JsonResponse
    {
        $data = $request->validate(['note' => ['nullable', 'string', 'max:500']]);

        return $this->guard(fn () => $this->stopPayload($this->delivery->skip($stop, $this->driver($request), $data['note'] ?? null)->load(['customer', 'orders.lines'])));
    }

    public function unskip(Request $request, TripStop $stop): JsonResponse
    {
        return $this->guard(fn () => $this->stopPayload($this->delivery->unskip($stop, $this->driver($request))->load(['customer', 'orders.lines'])));
    }

    /** Re-sequence the open stops starting from the driver's current position. */
    public function reoptimize(Request $request, Trip $trip): JsonResponse
    {
        $this->authorizeTrip($request, $trip);
        $data = $request->validate([
            'lat' => ['required', 'numeric', 'between:-90,90'],
            'lng' => ['required', 'numeric', 'between:-180,180'],
        ]);

        try {
            $result = $this->planning->reoptimizeFrom($trip, (float) $data['lat'], (float) $data['lng']);
        } catch (PlanningException $e) {
            return $this->error(409, 'cannot_reoptimize', $e->getMessage());
        }

        $response = $this->trip($request, $trip->fresh());
        $payload = $response->getData(true);
        $payload['meta'] = ['engine' => $result['engine'], 'changed' => $result['changed']];

        return response()->json($payload);
    }

    /**
     * Barcode lookup: find the stop of one of the driver's active trips by
     * order (S407…) or waybill (S306…) number.
     */
    public function lookup(Request $request): JsonResponse
    {
        $code = trim((string) $request->validate(['code' => ['required', 'string', 'max:60']])['code']);

        $order = Order::query()->with('trip')
            ->where(fn ($q) => $q->where('number', $code)->orWhere('waybill_no', $code))
            ->whereHas('trip', fn ($q) => $q->where('driver_id', $this->driver($request)->id)
                ->whereIn('status', [TripStatus::Ready->value, TripStatus::InProgress->value]))
            ->orderByDesc('id')
            ->first();

        if ($order === null || $order->trip_stop_id === null) {
            return $this->error(404, 'not_found', __('Bu nömrə ilə aktiv reysinizdə sənəd tapılmadı.'));
        }

        return response()->json(['data' => ['trip_id' => $order->trip_id, 'stop_id' => $order->trip_stop_id, 'order_id' => $order->id, 'number' => $order->number]]);
    }

    /**
     * Sales documents and returns of the driver: orders on the driver's
     * ready / in-progress trips (state=open) or finished in the last 7 days
     * (state=done).
     */
    public function documents(Request $request): JsonResponse
    {
        $data = $request->validate([
            'kind' => ['nullable', 'in:sales,returns'],
            'state' => ['nullable', 'in:open,done'],
            'q' => ['nullable', 'string', 'max:100'],
        ]);
        $driver = $this->driver($request);
        $done = ($data['state'] ?? 'open') === 'done';
        $like = '%'.trim((string) ($data['q'] ?? '')).'%';
        $final = [OrderStatus::Delivered->value, OrderStatus::PartiallyDelivered->value, OrderStatus::Failed->value, OrderStatus::Returned->value];

        $base = Order::query()
            ->whereHas('trip', fn ($q) => $q->where('driver_id', $driver->id)->when(
                $done,
                fn ($q) => $q->whereDate('planned_date', '>=', today()->subDays(7)),
                fn ($q) => $q->whereIn('status', [TripStatus::Ready->value, TripStatus::InProgress->value]),
            ))
            ->when($done, fn ($q) => $q->whereIn('status', $final), fn ($q) => $q->whereNotIn('status', [...$final, OrderStatus::Cancelled->value]))
            ->when(filled($data['q'] ?? null), fn ($q) => $q->where(fn ($q) => $q->where('number', 'like', $like)->orWhere('waybill_no', 'like', $like)
                ->orWhereHas('customer', fn ($q) => $q->where('name', 'like', $like)->orWhere('code', 'like', $like))));

        $returns = fn ($q) => $q->where('type', OrderType::Return->value);
        $sales = fn ($q) => $q->where('type', '!=', OrderType::Return->value);
        $counts = ['sales' => (clone $base)->where($sales)->count(), 'returns' => (clone $base)->where($returns)->count()];

        $orders = (clone $base)->where(($data['kind'] ?? 'sales') === 'returns' ? $returns : $sales)
            ->with(['customer', 'trip', 'tripStop'])
            ->orderByDesc('trip_id')->orderBy('id')->limit(500)->get();

        return response()->json([
            'data' => $orders->map(fn (Order $o) => [
                'order_id' => $o->id,
                'number' => $o->number,
                'waybill_no' => $o->waybill_no,
                'type' => $o->type->value,
                'status' => $o->status->value,
                'date' => ($o->order_date ?? $o->trip?->planned_date)?->toDateString(),
                'customer' => ['code' => $o->customer?->code, 'name' => $o->customer?->name, 'address' => $o->ship_to_address ?? $o->customer?->address],
                'total_amount' => (float) $o->total_amount,
                'total_boxes' => $o->total_boxes,
                'trip' => $o->trip ? ['id' => $o->trip->id, 'number' => $o->trip->number, 'status' => $o->trip->status->value] : null,
                'stop' => $o->tripStop ? ['id' => $o->tripStop->id, 'sequence' => $o->tripStop->sequence, 'status' => $o->tripStop->status->value] : null,
            ])->values(),
            'meta' => $counts,
        ]);
    }

    /** Batched GPS points (the app buffers while offline). */
    public function gps(Request $request): JsonResponse
    {
        $data = $request->validate([
            'points' => ['required', 'array', 'min:1', 'max:500'],
            'points.*.lat' => ['required', 'numeric', 'between:-90,90'],
            'points.*.lng' => ['required', 'numeric', 'between:-180,180'],
            'points.*.accuracy' => ['nullable', 'numeric', 'min:0'],
            'points.*.speed' => ['nullable', 'numeric'],
            'points.*.heading' => ['nullable', 'numeric'],
            'points.*.battery' => ['nullable', 'integer', 'between:0,100'],
            'points.*.is_mock' => ['nullable', 'boolean'],
            'points.*.recorded_at' => ['required', 'date'],
        ]);

        $driver = $this->driver($request);
        $tripId = Trip::query()->where('driver_id', $driver->id)->where('status', TripStatus::InProgress->value)->value('id');
        $points = collect($data['points'])
            ->filter(fn ($p) => Geo::isValidPoint($p['lat'], $p['lng']))
            ->sortBy('recorded_at')
            ->values();

        $rows = $points->map(fn ($p) => [
            'tenant_id' => $driver->tenant_id,
            'driver_id' => $driver->id,
            'trip_id' => $tripId,
            'lat' => $p['lat'],
            'lng' => $p['lng'],
            'accuracy_m' => $p['accuracy'] ?? null,
            'speed_kmh' => isset($p['speed']) ? round($p['speed'] * 3.6, 1) : null,
            'heading' => $p['heading'] ?? null,
            'battery' => $p['battery'] ?? null,
            'is_mock' => (bool) ($p['is_mock'] ?? false),
            'recorded_at' => ClientTime::parse($p['recorded_at']),
            'created_at' => now(),
        ])->all();

        foreach (array_chunk($rows, 200) as $chunk) {
            GpsPing::query()->insert($chunk);
        }

        if ($last = $points->last()) {
            $driver->forceFill([
                'last_lat' => $last['lat'],
                'last_lng' => $last['lng'],
                'last_seen_at' => ClientTime::parse($last['recorded_at']),
                'last_battery' => $last['battery'] ?? $driver->last_battery,
                'last_is_mock' => (bool) ($last['is_mock'] ?? false),
            ])->saveQuietly();
        }

        return response()->json(['stored' => count($rows)]);
    }

    public function reasons(): JsonResponse
    {
        return response()->json(['data' => Reason::query()->where('is_active', true)
            ->whereIn('kind', [ReasonKind::DeliveryFailed->value, ReasonKind::PartialDelivery->value, ReasonKind::Return->value])
            ->orderBy('kind')->orderBy('sort')->get()
            ->map(fn (Reason $r) => ['kind' => $r->kind->value, 'code' => $r->code, 'name' => $r->name, 'requires_photo' => $r->requires_photo, 'requires_note' => $r->requires_note])]);
    }

    // ------------------------------------------------------------------

    private function authorizeTrip(Request $request, Trip $trip): void
    {
        abort_unless($trip->driver_id === $this->driver($request)->id, 404);
    }

    private function guard(callable $callback): JsonResponse
    {
        try {
            return response()->json(['data' => $callback()]);
        } catch (DeliveryException $e) {
            return $this->error($e->errorCode === 'forbidden' ? 403 : 409, $e->errorCode, $e->getMessage());
        }
    }

    /**
     * Vehicle inspection is due only on the first departure of the day (no
     * pre-trip check of this vehicle by this driver today) and on the last
     * return of the day (no other open trip today, no post-trip check yet).
     */
    private function inspectionFlags(Trip $trip, Driver $driver): array
    {
        if (! $driver->require_inspection || ! app(\App\Support\Tenancy\CurrentTenant::class)->getOrFail()->hasModule(\App\Support\Modules::FLEET)) {
            return ['inspection_on_start' => false, 'inspection_on_finish' => false];
        }

        $done = VehicleInspection::query()->where('driver_id', $driver->id)->where('vehicle_id', $trip->vehicle_id)
            ->whereDate('created_at', today())->pluck('type')->unique();
        $otherOpen = Trip::query()->where('driver_id', $driver->id)->whereKeyNot($trip->id)
            ->whereDate('planned_date', $trip->planned_date)
            ->whereIn('status', [TripStatus::Draft->value, TripStatus::Ready->value, TripStatus::InProgress->value])->exists();

        return [
            'inspection_on_start' => $trip->vehicle_id !== null && ! $done->contains('pre_trip'),
            'inspection_on_finish' => $trip->vehicle_id !== null && ! $otherOpen && ! $done->contains('post_trip'),
        ];
    }

    private function tripSummary(Trip $trip): array
    {
        return [
            'id' => $trip->id,
            'number' => $trip->number,
            'status' => $trip->status->value,
            'planned_date' => $trip->planned_date->toDateString(),
            'vehicle' => $trip->vehicle ? ['plate' => $trip->vehicle->plate, 'name' => $trip->vehicle->name] : null,
            'warehouse' => $trip->warehouse?->name,
            'region' => $trip->region?->name,
            'reys_no' => $trip->reys_no,
            'orders_count' => $trip->orders_count,
            'returns_count' => $trip->returns_count,
            'total_boxes' => $trip->total_boxes,
            'stops_count' => $trip->stops_count,
            'stops_done' => $trip->stops()->whereIn('status', ['completed', 'partial', 'failed'])->count(),
            'distance_km' => round($trip->planned_distance_m / 1000, 1),
            'planned_start_at' => $trip->planned_start_at?->toIso8601String(),
            'planned_end_at' => $trip->planned_end_at?->toIso8601String(),
            'cod_amount' => (float) $trip->cod_amount,
            'total_weight_kg' => $trip->total_weight_kg,
        ];
    }

    private function stopPayload(TripStop $stop): array
    {
        $customer = $stop->customer;

        return [
            'id' => $stop->id,
            'sequence' => $stop->sequence,
            'status' => $stop->status->value,
            'lat' => $stop->lat,
            'lng' => $stop->lng,
            'eta' => ($stop->eta_at ?? $stop->planned_arrival_at)?->toIso8601String(),
            'window' => $stop->window_from ? substr($stop->window_from, 0, 5).'-'.substr((string) $stop->window_to, 0, 5) : null,
            'arrived_at' => $stop->arrived_at?->toIso8601String(),
            'completed_at' => $stop->completed_at?->toIso8601String(),
            'customer' => [
                'code' => $customer?->code,
                'name' => $customer?->name,
                'address' => $customer?->address,
                'phone' => $customer?->phone,
                'contact_person' => $customer?->contact_person,
                'notes' => $customer?->notes,
            ],
            'orders' => $stop->orders->map(fn (Order $o) => [
                'id' => $o->id,
                'number' => $o->number,
                'type' => $o->type->value,
                'waybill_no' => $o->waybill_no,
                'total_boxes' => $o->total_boxes,
                'total_weight_kg' => $o->total_weight_kg,
                'status' => $o->status->value,
                'payment_method' => $o->payment_method->value,
                'total_amount' => (float) $o->total_amount,
                'cod_amount' => (float) $o->cod_amount,
                'notes' => $o->notes,
                'lines' => $o->lines->map(fn ($l) => [
                    'id' => $l->id, 'sku' => $l->sku, 'name' => $l->name, 'unit' => $l->unit,
                    'quantity' => $l->quantity, 'unit_price' => $l->unit_price, 'amount' => $l->amount,
                    'delivered_qty' => $l->delivered_qty,
                ])->values(),
            ])->values(),
        ];
    }

    private function error(int $status, string $code, string $message): JsonResponse
    {
        return response()->json(['error' => ['code' => $code, 'message' => $message]], $status);
    }
}
