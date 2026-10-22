<?php

namespace App\Http\Controllers\Api\V1;

use App\Enums\OrderStatus;
use App\Http\Resources\OrderResource;
use App\Models\Order;
use App\Models\OrderEvent;
use App\Services\Orders\InvalidTransitionException;
use App\Services\Orders\OrderLockedException;
use App\Services\Orders\OrderService;
use App\Support\Validation\PayloadRules;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;

/**
 * Sales / delivery orders coming from the ERP.
 *
 * An order can be replaced by the ERP while it is `new` (or `failed`). Once it
 * is planned into a trip the content is locked and the API returns 409.
 */
class OrderController extends ApiController
{
    public function __construct(private OrderService $orders)
    {
    }

    /**
     * List orders.
     *
     * Filter with `status`, `delivery_date`, `updated_since` (incremental sync of
     * delivery results back into the ERP) or `external_id`.
     */
    public function index(Request $request): AnonymousResourceCollection
    {
        $request->validate([
            'status' => ['nullable', 'array'],
            'status.*' => [Rule::enum(OrderStatus::class)],
            'delivery_date' => ['nullable', 'date'],
            'updated_since' => ['nullable', 'date'],
            'external_id' => ['nullable', 'string', 'max:100'],
            'per_page' => ['nullable', 'integer', 'between:1,200'],
        ]);

        $orders = Order::query()->with(['customer', 'warehouse', 'region', 'lines', 'failedReason'])
            ->when($request->query('status'), fn ($q, $v) => $q->whereIn('status', (array) $v))
            ->when($request->query('delivery_date'), fn ($q, $v) => $q->whereDate('delivery_date', $v))
            ->when($request->query('updated_since'), fn ($q, $v) => $q->where('updated_at', '>=', Carbon::parse($v)))
            ->when($request->query('external_id'), fn ($q, $v) => $q->where('external_id', $v)->where('source', $this->source($request)))
            ->orderBy('id')
            ->paginate((int) $request->query('per_page', 50));

        return OrderResource::collection($orders);
    }

    /** Get one order by internal id. */
    public function show(Order $order): OrderResource
    {
        return new OrderResource($order->load(['customer', 'warehouse', 'region', 'lines', 'failedReason']));
    }

    /** Get one order by its ERP id (uses the key's source or the X-Source header). */
    public function showExternal(Request $request, string $externalId): OrderResource
    {
        $order = Order::query()->fromSource($this->source($request), $externalId)->firstOrFail();

        return $this->show($order);
    }

    /**
     * Create or replace an order.
     *
     * Matches on (source, external_id). Responds 201 when created, 200 when
     * replaced and 409 when the order is already in progress.
     */
    public function upsert(Request $request): JsonResponse
    {
        $data = $request->validate(PayloadRules::order());

        try {
            [$order, $created] = $this->orders->upsert($data, $this->source($request), 'api');
        } catch (OrderLockedException $e) {
            $this->log($request, 'order.upsert', 'order', $data['external_id'] ?? null, 'error', 409, $e->getMessage());

            return response()->json(['error' => ['code' => 'order_locked', 'message' => $e->getMessage()]], 409);
        }

        $this->log($request, 'order.upsert', 'order', $data['external_id'] ?? $order->number, 'ok', $created ? 201 : 200);

        return (new OrderResource($order->load(['customer', 'warehouse', 'region', 'lines'])))->response()->setStatusCode($created ? 201 : 200);
    }

    /** Create or replace up to 500 orders; each one is validated separately. */
    public function batchUpsert(Request $request): JsonResponse
    {
        $source = $this->source($request);

        return $this->batch($request, PayloadRules::order(), 'order', fn (array $d) => $this->orders->upsert($d, $source, 'api'));
    }

    /**
     * Report ERP waybill (irsaliyə) numbers for orders, e.g. after the ERP
     * created the dispatch documents for a ready trip.
     */
    public function waybills(Request $request): JsonResponse
    {
        $data = $request->validate([
            'items' => ['required', 'array', 'min:1', 'max:1000'],
            'items.*.order' => ['required', 'string', 'max:100'],
            'items.*.waybill_no' => ['nullable', 'string', 'max:60'],
        ]);

        $result = $this->orders->setWaybills(
            collect($data['items'])->mapWithKeys(fn ($i) => [$i['order'] => $i['waybill_no'] ?? null])->all(),
            $this->source($request),
        );
        $this->log($request, 'order.waybills', 'order', null, 'ok', 200);

        return response()->json(['data' => $result]);
    }

    /** Cancel an order that has not left the warehouse yet. */
    public function cancel(Request $request, Order $order): JsonResponse
    {
        $data = $request->validate(['note' => ['nullable', 'string', 'max:500']]);

        try {
            $this->orders->transition($order, OrderStatus::Cancelled, ['channel' => 'api', 'note' => $data['note'] ?? null]);
        } catch (InvalidTransitionException $e) {
            return response()->json(['error' => ['code' => 'invalid_transition', 'message' => $e->getMessage()]], 409);
        }

        $this->log($request, 'order.cancel', 'order', $order->external_id ?? $order->number, 'ok', 200);

        return (new OrderResource($order->load(['customer', 'warehouse', 'region', 'lines'])))->response();
    }

    /** Status history of an order (who, when, where, why). */
    public function events(Order $order): JsonResponse
    {
        return response()->json(['data' => $order->events()->with('reason')->get()->map(fn (OrderEvent $e) => [
            'from' => $e->from_status?->value,
            'to' => $e->to_status->value,
            'channel' => $e->channel,
            'reason' => $e->reason?->code,
            'note' => $e->note,
            'lat' => $e->lat,
            'lng' => $e->lng,
            'at' => $e->created_at?->toIso8601String(),
        ])]);
    }
}
