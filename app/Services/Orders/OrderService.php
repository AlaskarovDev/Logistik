<?php

namespace App\Services\Orders;

use App\Enums\OrderStatus;
use App\Events\OrderStatusChanged;
use App\Http\Resources\OrderResource;
use App\Models\Customer;
use App\Models\Item;
use App\Models\Order;
use App\Models\OrderEvent;
use App\Models\Warehouse;
use App\Models\Zone;
use App\Services\Costs\TariffService;
use App\Services\Delivery\OrderDeliveryInfo;
use App\Services\MasterDataService;
use App\Services\Webhooks\WebhookDispatcher;
use App\Support\EventClock;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class OrderService
{
    private const HEADER_FIELDS = [
        'type', 'waybill_no', 'salesman_code', 'order_date', 'delivery_date', 'window_from', 'window_to', 'priority', 'payment_method',
        'cod_amount', 'currency', 'ship_to_name', 'ship_to_address', 'ship_to_phone', 'lat', 'lng', 'notes', 'meta',
    ];

    public function __construct(
        private MasterDataService $masterData,
        private WebhookDispatcher $webhooks,
        private TariffService $tariffs,
        private OrderDeliveryInfo $delivery,
    ) {
    }

    /**
     * Create or replace an order from a validated payload (API, Excel or a
     * connector). Matching is by (source, external_id), else by number.
     *
     * @return array{0: Order, 1: bool} order and whether it was created
     *
     * @throws OrderLockedException
     */
    public function upsert(array $data, string $source, string $channel = 'api', ?int $userId = null): array
    {
        return DB::transaction(function () use ($data, $source, $channel, $userId) {
            // Columns with a default: an explicit null means "not given".
            foreach (['type', 'priority', 'payment_method', 'cod_amount', 'currency'] as $field) {
                if (array_key_exists($field, $data) && $data[$field] === null) {
                    unset($data[$field]);
                }
            }
            $externalId = filled($data['external_id'] ?? null) ? (string) $data['external_id'] : null;

            $order = $externalId !== null
                ? Order::query()->fromSource($source, $externalId)->lockForUpdate()->first()
                : null;
            if ($order === null && filled($data['number'] ?? null)) {
                $order = Order::query()->where('number', $data['number'])->lockForUpdate()->first();
                if ($order && $externalId !== null && $order->external_id !== null && $order->external_id !== $externalId) {
                    throw ValidationException::withMessages(['number' => __('Bu nömrə başqa xarici sifarişə məxsusdur.')]);
                }
            }

            $created = $order === null;
            if (! $created && ! $order->status->isEditable()) {
                throw new OrderLockedException(__('Sifariş ":n" artıq ":s" statusundadır və dəyişdirilə bilməz.', [
                    'n' => $order->number, 's' => $order->status->getLabel(),
                ]));
            }

            $order ??= new Order;
            $order->fill(Arr::only($data, self::HEADER_FIELDS));
            $order->customer_id = $this->resolveCustomer($data, $source)->id;
            $order->warehouse_id = $this->resolveWarehouseId($data);
            if ($created) {
                $order->source = $source;
                $order->external_id = $externalId;
                $order->number = $data['number'] ?? $this->nextNumber();
                $order->order_date ??= now()->toDateString();
            }

            $order->zone_id = $this->resolveZoneId($order);
            $customer = Customer::query()->find($order->customer_id);
            $order->region_id = filled($data['region_code'] ?? null)
                ? $this->masterData->region($data['region_code'])->id
                : $customer?->region_id;
            $order->salesman_code ??= $customer?->salesman_code;
            $order->save();

            $this->replaceLines($order, $data['lines'] ?? []);
            $order->recalculateTotals();
            if (isset($data['total_boxes'])) {
                $order->total_boxes = (float) $data['total_boxes'];
            }
            if (! array_key_exists('cod_amount', $data) && $order->payment_method->isCollectedOnDelivery()) {
                $order->cod_amount = $order->total_amount;
            }
            // A given fee is kept as is; null hands the order back to the tariffs.
            if (array_key_exists('delivery_fee', $data)) {
                $order->delivery_fee_manual = $data['delivery_fee'] !== null;
                $order->delivery_fee = $data['delivery_fee'];
                $order->tariff_id = null;
            }
            $this->tariffs->apply($order);
            $order->state_at_ms = EventClock::next($order->state_at_ms);
            $order->save();

            OrderEvent::query()->create([
                'order_id' => $order->id,
                'from_status' => null,
                'to_status' => $order->status,
                'channel' => $channel,
                'user_id' => $userId,
                'note' => $created ? 'created' : 'updated',
            ]);

            $this->webhooks->dispatch($created ? 'order.created' : 'order.updated', $this->payload($order));

            return [$order, $created];
        });
    }

    /**
     * Move an order through its lifecycle, recording who/where/why.
     *
     * @param  array{channel?: string, user_id?: int|null, reason_id?: int|null, note?: string|null, lat?: float|null, lng?: float|null, at?: \Illuminate\Support\Carbon|null}  $context  "at": when it really happened, if reported later
     *
     * @throws InvalidTransitionException
     */
    public function transition(Order $order, OrderStatus $to, array $context = []): Order
    {
        return DB::transaction(function () use ($order, $to, $context) {
            $order->refresh();
            $from = $order->status;
            if ($from === $to) {
                return $order;
            }
            if (! $from->canTransitionTo($to)) {
                throw new InvalidTransitionException($from, $to);
            }

            $order->status = $to;
            $order->state_at_ms = EventClock::next($order->state_at_ms, $context['at'] ?? null);
            if (in_array($to, [OrderStatus::Delivered, OrderStatus::PartiallyDelivered], true)) {
                $order->delivered_at = now();
            }
            if ($to === OrderStatus::Failed) {
                $order->failed_reason_id = $context['reason_id'] ?? null;
            }
            if ($to === OrderStatus::New) {
                // Back to the planning pool.
                $order->trip_id = null;
                $order->trip_stop_id = null;
            }
            $order->save();

            OrderEvent::query()->create([
                'order_id' => $order->id,
                'from_status' => $from,
                'to_status' => $to,
                'channel' => $context['channel'] ?? 'web',
                'user_id' => $context['user_id'] ?? auth()->id(),
                'reason_id' => $context['reason_id'] ?? null,
                'note' => $context['note'] ?? null,
                'lat' => $context['lat'] ?? null,
                'lng' => $context['lng'] ?? null,
            ]);

            OrderStatusChanged::dispatch($order, $from, $to);

            $payload = $this->payload($order) + ['previous_status' => $from->value];
            $this->webhooks->dispatch('order.status_changed', $payload);
            $specific = match ($to) {
                OrderStatus::Delivered, OrderStatus::PartiallyDelivered => 'order.delivered',
                OrderStatus::Failed => 'order.failed',
                OrderStatus::Cancelled => 'order.cancelled',
                default => null,
            };
            if ($specific) {
                $this->webhooks->dispatch($specific, $payload);
            }

            return $order;
        });
    }

    /** Webhook data: the order as in the API plus who delivers it. */
    public function payload(Order $order): array
    {
        $order->loadMissing(['customer', 'warehouse', 'region', 'lines', 'failedReason']);

        return (new OrderResource($order))->resolve() + ['delivery' => $this->delivery->for($order)];
    }

    private function resolveCustomer(array $data, string $source): Customer
    {
        if (isset($data['customer']) && is_array($data['customer'])) {
            $customer = $data['customer'];
            // An ERP without coordinates must not erase the point set on the map here.
            foreach (['lat', 'lng'] as $field) {
                if (($customer[$field] ?? null) === null) {
                    unset($customer[$field]);
                }
            }
            // A full customer block is upserted; a bare reference is looked up.
            if (filled($customer['name'] ?? null) && filled($customer['code'] ?? null)) {
                return $this->masterData->upsertCustomer($customer, $source)[0];
            }
            $found = $this->findCustomer($customer['external_id'] ?? null, $customer['code'] ?? null, $source);
        } else {
            $found = $this->findCustomer($data['customer_external_id'] ?? null, $data['customer_code'] ?? null, $source);
        }

        return $found ?? throw ValidationException::withMessages(['customer' => __('Müştəri tapılmadı.')]);
    }

    private function findCustomer(?string $externalId, ?string $code, string $source): ?Customer
    {
        if (filled($externalId)) {
            $found = Customer::query()->fromSource($source, (string) $externalId)->first();
            if ($found) {
                return $found;
            }
        }

        return filled($code) ? Customer::query()->where('code', $code)->first() : null;
    }

    private function resolveWarehouseId(array $data): ?int
    {
        $code = $data['warehouse_code'] ?? null;
        if (blank($code)) {
            return null;
        }

        return Warehouse::query()->where('code', $code)->value('id')
            ?? throw ValidationException::withMessages(['warehouse_code' => __('Anbar tapılmadı: :c', ['c' => $code])]);
    }

    private function resolveZoneId(Order $order): ?int
    {
        if ($order->lat !== null && $order->lng !== null) {
            return Zone::locate($order->lat, $order->lng)?->id;
        }

        return Customer::query()->whereKey($order->customer_id)->value('zone_id');
    }

    private function replaceLines(Order $order, array $lines): void
    {
        $order->lines()->delete();

        $skus = array_filter(array_map(fn ($l) => $l['sku'] ?? null, $lines));
        $items = Item::query()->with('units')->whereIn('sku', $skus)->get()->keyBy('sku');
        // Some ERPs (1C) reference items by their own id instead of a code.
        $externalIds = array_filter(array_map(fn ($l) => isset($l['sku']) ? null : ($l['item_external_id'] ?? null), $lines));
        $byExternal = $externalIds === [] ? collect() : Item::query()->with('units')
            ->where('source', $order->source)->whereIn('external_id', $externalIds)->get()->keyBy('external_id');

        foreach (array_values($lines) as $i => $line) {
            /** @var Item|null $item */
            $item = isset($line['sku']) ? $items->get($line['sku']) : $byExternal->get($line['item_external_id'] ?? '');
            $line['sku'] ??= $item?->sku;
            $unit = $line['unit'] ?? $item?->unit ?? 'ədəd';
            $factor = (float) ($line['unit_factor'] ?? $item?->factorFor($unit) ?? 1);
            $qty = (float) $line['quantity'];
            $price = (float) ($line['unit_price'] ?? 0);
            $discount = (float) ($line['discount'] ?? 0);

            $order->lines()->create([
                'line_no' => $line['line_no'] ?? $i + 1,
                'external_line_id' => $line['external_line_id'] ?? null,
                'item_id' => $item?->id,
                'sku' => $line['sku'] ?? null,
                'name' => $line['name'] ?? $item?->name ?? ($line['sku'] ?? '—'),
                'unit' => $unit,
                'unit_factor' => $factor,
                'quantity' => $qty,
                'unit_price' => $price,
                'discount' => $discount,
                'amount' => $line['amount'] ?? round($qty * $price - $discount, 2),
                'weight_kg' => $line['weight_kg'] ?? round($qty * $factor * ($item?->weight_kg ?? 0), 3),
                'volume_m3' => $line['volume_m3'] ?? round($qty * $factor * ($item?->volume_m3 ?? 0), 6),
                'boxes' => $line['boxes'] ?? $this->boxes($item, $qty * $factor),
                'lot_no' => $line['lot_no'] ?? null,
            ]);
        }
    }

    /**
     * Attach ERP waybill (irsaliyə) numbers to orders, whatever their status.
     * Keys are matched against external_id (for $source) first, then number.
     *
     * @param  array<string, string|null>  $waybills  order reference => waybill number
     * @return array{matched: int, missing: list<string>}
     */
    public function setWaybills(array $waybills, string $source): array
    {
        $matched = 0;
        $missing = [];
        foreach ($waybills as $ref => $waybill) {
            $ref = (string) $ref;
            $order = Order::query()->fromSource($source, $ref)->first() ?? Order::query()->where('number', $ref)->first();
            if ($order === null) {
                $missing[] = $ref;
                continue;
            }
            if ($order->waybill_no !== $waybill) {
                $order->forceFill(['waybill_no' => $waybill])->save();
            }
            $matched++;
        }

        return ['matched' => $matched, 'missing' => $missing];
    }

    /** Cases for a base-unit quantity, using the item's largest packing unit. */
    private function boxes(?Item $item, float $baseQty): float
    {
        $case = $item?->units->where('factor', '>', 1)->max('factor');

        return $case ? round($baseQty / $case, 2) : 0.0;
    }

    private function nextNumber(): string
    {
        $prefix = 'ORD-'.now()->format('ymd').'-';
        do {
            $number = $prefix.Str::upper(Str::random(5));
        } while (Order::query()->withTrashed()->where('number', $number)->exists());

        return $number;
    }
}
