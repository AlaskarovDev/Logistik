<?php

namespace App\Services\Delivery;

use App\Enums\OrderStatus;
use App\Enums\ReasonKind;
use App\Enums\StopStatus;
use App\Enums\TripStatus;
use App\Models\Driver;
use App\Models\Order;
use App\Models\Payment;
use App\Models\ProofOfDelivery;
use App\Models\Reason;
use App\Models\TripStop;
use App\Services\Messaging\CustomerNotifier;
use App\Services\Orders\OrderService;
use App\Services\Webhooks\WebhookDispatcher;
use App\Support\ClientTime;
use App\Support\Geo\Geo;
use App\Support\Tenancy\CurrentTenant;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

/**
 * Executes deliveries reported by drivers: arrival (geofence), per-order
 * outcome with line quantities, proof (signature/photos) and payment.
 * Every write is idempotent on the client's UUID so an offline app can
 * safely retry.
 */
class DeliveryService
{
    public function __construct(
        private OrderService $orders,
        private WebhookDispatcher $webhooks,
        private CurrentTenant $current,
        private CustomerNotifier $notifier,
    ) {
    }

    public function geofenceRadius(): int
    {
        return (int) $this->current->getOrFail()->setting('delivery.geofence_m', 300);
    }

    public function arrive(TripStop $stop, Driver $driver, array $ctx): TripStop
    {
        $this->assertDriverOwnsStop($stop, $driver);
        if ($stop->status->isDone()) {
            return $stop;
        }

        $distance = $this->distanceTo($stop, $ctx['lat'] ?? null, $ctx['lng'] ?? null);
        $this->assertGeofence($driver, $stop, $ctx['lat'] ?? null, $ctx['lng'] ?? null, $distance);
        $this->assertSequence($stop, $driver);

        $stop->forceFill([
            'status' => StopStatus::Arrived,
            'arrived_at' => ClientTime::parse($ctx['occurred_at'] ?? null) ?? now(),
            'arrival_lat' => $ctx['lat'] ?? null,
            'arrival_lng' => $ctx['lng'] ?? null,
            'arrival_distance_m' => $distance,
        ])->save();

        return $stop;
    }

    /**
     * @param  array{client_uuid: string, orders: list<array{order_id: int, outcome: string, reason_code?: string|null, lines?: list<array{line_id: int, delivered_qty: float, reason_code?: string|null}>}>, recipient_name?: string|null, note?: string|null, lat?: float|null, lng?: float|null, accuracy?: float|null, occurred_at?: string|null, payment?: array{amount: float, method: string}|null}  $data
     */
    public function complete(TripStop $stop, Driver $driver, array $data, ?UploadedFile $signature = null, array $photos = []): ProofOfDelivery
    {
        $existing = ProofOfDelivery::query()->where('client_uuid', $data['client_uuid'])->first();
        if ($existing !== null) {
            // A retried request from the offline queue — only for the same stop and driver.
            if ($existing->trip_stop_id !== $stop->id || $existing->driver_id !== $driver->id) {
                throw new DeliveryException(__('Bu əməliyyat ID-si artıq istifadə olunub.'), 'forbidden');
            }

            return $existing;
        }

        $this->assertDriverOwnsStop($stop, $driver);
        if ($stop->status->isDone()) {
            throw new DeliveryException(__('Bu dayanacaq artıq tamamlanıb.'), 'stop_done');
        }

        $distance = $this->distanceTo($stop, $data['lat'] ?? null, $data['lng'] ?? null);
        $outside = $distance !== null && $distance > $this->geofenceRadius();
        if ($stop->arrived_at === null) {
            $this->assertGeofence($driver, $stop, $data['lat'] ?? null, $data['lng'] ?? null, $distance);
            $this->assertSequence($stop, $driver);
        }

        $orders = $stop->orders()->with('lines')->get()->keyBy('id');
        $outcomes = collect($data['orders'])->keyBy('order_id');
        $missing = $orders->keys()->diff($outcomes->keys());
        $foreign = $outcomes->keys()->diff($orders->keys());
        if ($missing->isNotEmpty() || $foreign->isNotEmpty()) {
            throw ValidationException::withMessages(['orders' => __('Dayanacağın bütün sifarişləri üçün nəticə göndərilməlidir.')]);
        }

        $reasons = Reason::query()->where('is_active', true)->get();
        $needsPhoto = false;

        return DB::transaction(function () use ($stop, $driver, $data, $signature, $photos, $orders, $outcomes, $reasons, $distance, $outside, &$needsPhoto) {
            $occurredAt = isset($data['occurred_at']) ? ClientTime::parse($data['occurred_at']) : now();
            $ctx = ['channel' => 'mobile', 'user_id' => $driver->user_id, 'lat' => $data['lat'] ?? null, 'lng' => $data['lng'] ?? null];
            $results = [];

            foreach ($orders as $order) {
                $results[$order->id] = $this->resolveOutcome($order, $outcomes[$order->id], $reasons, $needsPhoto);
            }

            if ($needsPhoto && $photos === []) {
                throw ValidationException::withMessages(['photos' => __('Seçilmiş səbəb üçün foto tələb olunur.')]);
            }

            $stopStatus = match (true) {
                collect($results)->every(fn ($r) => $r[0] === OrderStatus::Delivered) => StopStatus::Completed,
                collect($results)->every(fn ($r) => $r[0] === OrderStatus::Failed) => StopStatus::Failed,
                default => StopStatus::Partial,
            };

            $pod = ProofOfDelivery::query()->create([
                'client_uuid' => $data['client_uuid'],
                'trip_stop_id' => $stop->id,
                'driver_id' => $driver->id,
                'outcome' => $stopStatus->value,
                'order_ids' => $orders->keys()->values()->all(),
                'recipient_name' => $data['recipient_name'] ?? null,
                'signature_path' => $signature ? $this->store($signature, $data['client_uuid'].'-signature') : null,
                'photo_paths' => array_values(array_map(fn (UploadedFile $f, $i) => $this->store($f, $data['client_uuid']."-photo{$i}"), $photos, array_keys($photos))),
                'lat' => $data['lat'] ?? null,
                'lng' => $data['lng'] ?? null,
                'accuracy_m' => $data['accuracy'] ?? null,
                'distance_m' => $distance,
                'outside_geofence' => $outside,
                'note' => $data['note'] ?? null,
                'occurred_at' => $occurredAt,
            ]);

            // After the proof is stored: the order events carry it.
            foreach ($orders as $order) {
                [$to, $details] = $results[$order->id];
                $this->orders->transition($order, $to, $ctx + $details + ['at' => $occurredAt]);
            }

            if (! empty($data['payment']['amount']) && (float) $data['payment']['amount'] > 0) {
                // Never more than the COD of the orders actually handed over (+1% rounding tolerance).
                $collectable = round($orders->filter(fn (Order $o) => $o->fresh()->status !== OrderStatus::Failed)
                    ->sum(fn (Order $o) => (float) $o->cod_amount), 2);
                if ((float) $data['payment']['amount'] > $collectable * 1.01) {
                    throw ValidationException::withMessages(['payment.amount' => __('Ödəniş məbləği toplanmalı məbləği (:c) keçə bilməz.', ['c' => number_format($collectable, 2)])]);
                }
                $this->collectPayment($stop, $driver, $orders->values()->all(), $data['payment'], $data['client_uuid'], $occurredAt);
            }

            $stop->forceFill([
                'status' => $stopStatus,
                'completed_at' => $occurredAt,
                'arrived_at' => $stop->arrived_at ?? $occurredAt,
                'arrival_lat' => $stop->arrival_lat ?? ($data['lat'] ?? null),
                'arrival_lng' => $stop->arrival_lng ?? ($data['lng'] ?? null),
                'arrival_distance_m' => $stop->arrival_distance_m ?? $distance,
            ])->save();

            $this->refreshEtas($stop);
            $this->notifier->stopCompleted($stop);

            return $pod;
        });
    }

    public function skip(TripStop $stop, Driver $driver, ?string $note = null): TripStop
    {
        $this->assertDriverOwnsStop($stop, $driver);
        if (! $stop->status->isDone()) {
            $stop->forceFill(['status' => StopStatus::Skipped, 'notes' => trim(($stop->notes ? $stop->notes."\n" : '').($note ?? ''))])->save();
        }

        return $stop;
    }

    /** Undo a skip: the stop is pending again. */
    public function unskip(TripStop $stop, Driver $driver): TripStop
    {
        $this->assertDriverOwnsStop($stop, $driver);
        if ($stop->status === StopStatus::Skipped) {
            $stop->forceFill(['status' => StopStatus::Pending])->save();
        }

        return $stop;
    }

    /** Pending stops after $stop get their ETA shifted by the current delay. */
    public function refreshEtas(TripStop $stop): void
    {
        if ($stop->planned_arrival_at === null) {
            return;
        }
        $delay = $stop->planned_arrival_at->diffInSeconds(now(), false);

        TripStop::query()->where('trip_id', $stop->trip_id)->where('sequence', '>', $stop->sequence)
            ->whereIn('status', [StopStatus::Pending->value, StopStatus::Skipped->value])
            ->get()
            ->each(fn (TripStop $next) => $next->forceFill(['eta_at' => $next->planned_arrival_at?->copy()->addSeconds(max(0, (int) $delay))])->save());
    }

    // ------------------------------------------------------------------

    /**
     * Checks the reported outcome and books the line quantities.
     *
     * @return array{0: OrderStatus, 1: array{reason_id?: int|null, note?: string|null}} the new status and details of the transition
     */
    private function resolveOutcome(Order $order, array $outcome, $reasons, bool &$needsPhoto): array
    {
        $kind = $outcome['outcome'];
        $reason = null;
        if (! empty($outcome['reason_code'])) {
            $reasonKind = $kind === 'failed' ? ReasonKind::DeliveryFailed : ReasonKind::PartialDelivery;
            $reason = $reasons->first(fn (Reason $r) => $r->kind === $reasonKind && $r->code === $outcome['reason_code']);
            if ($reason === null) {
                throw ValidationException::withMessages(['reason_code' => __('Naməlum səbəb kodu: :c', ['c' => $outcome['reason_code']])]);
            }
            $needsPhoto = $needsPhoto || $reason->requires_photo;
        }

        if ($kind === 'failed') {
            if ($reason === null) {
                throw ValidationException::withMessages(['reason_code' => __('Çatdırılmama səbəbi tələb olunur.')]);
            }
            $order->lines->each(fn ($line) => $line->update(['delivered_qty' => 0]));

            return [OrderStatus::Failed, ['reason_id' => $reason->id, 'note' => $outcome['note'] ?? null]];
        }

        if ($kind === 'delivered') {
            $order->lines->each(fn ($line) => $line->update(['delivered_qty' => $line->quantity]));

            return [OrderStatus::Delivered, []];
        }

        // partial: explicit quantities per line
        $given = collect($outcome['lines'] ?? [])->keyBy('line_id');
        $lineReasons = Reason::query()->ofKind(ReasonKind::PartialDelivery)->get()->keyBy('code');
        $any = false;
        $all = true;
        foreach ($order->lines as $line) {
            $qty = $given->has($line->id) ? (float) $given[$line->id]['delivered_qty'] : (float) $line->quantity;
            if ($qty < 0 || $qty > $line->quantity + 1e-9) {
                throw ValidationException::withMessages(['lines' => __('":n" üçün miqdar 0 ilə :q arasında olmalıdır.', ['n' => $line->name, 'q' => $line->quantity])]);
            }
            $lineReason = $given[$line->id]['reason_code'] ?? null;
            $line->update([
                'delivered_qty' => $qty,
                'reason_id' => $lineReason ? $lineReasons->get($lineReason)?->id : $line->reason_id,
            ]);
            $any = $any || $qty > 0;
            $all = $all && abs($qty - $line->quantity) < 1e-9;
        }

        $to = match (true) {
            $all => OrderStatus::Delivered,
            ! $any => OrderStatus::Failed,
            default => OrderStatus::PartiallyDelivered,
        };
        if ($to === OrderStatus::Failed && $reason === null) {
            throw ValidationException::withMessages(['reason_code' => __('Çatdırılmama səbəbi tələb olunur.')]);
        }

        return [$to, ['reason_id' => $reason?->id]];
    }

    /**
     * How the collected money divides among the orders of the stop, in the
     * order given; the parts always add up to the amount. Each order gets what
     * was due for the goods handed over, a difference is spread in proportion.
     *
     * @param  list<Order>  $orders
     * @return list<float>
     */
    private function allocate(float $amount, array $orders): array
    {
        $cents = (int) round($amount * 100);
        $cod = array_map(fn (Order $o) => $o->status === OrderStatus::Failed ? 0 : (int) round((float) $o->cod_amount * 100), $orders);
        $due = array_map(function (Order $o, int $cod) {
            $total = $o->lines->sum(fn ($l) => (float) $l->amount);
            $handed = $o->lines->sum(fn ($l) => $l->quantity > 0 ? $l->amount * min(1, ($l->delivered_qty ?? 0) / $l->quantity) : 0);

            return $total > 0 ? (int) round($cod * $handed / $total) : $cod;
        }, $orders, $cod);

        if ($cents <= array_sum($due)) {
            $parts = $this->split($cents, $due);
        } else {
            $open = array_map(fn (int $c, int $d) => max(0, $c - $d), $cod, $due);
            $rest = $this->split($cents - array_sum($due), array_sum($open) > 0 ? $open : $cod);
            $parts = array_map(fn (int $d, int $r) => $d + $r, $due, $rest);
        }

        return array_map(fn (int $p) => round($p / 100, 2), $parts);
    }

    /**
     * @param  list<int>  $weights
     * @return list<int>
     */
    private function split(int $cents, array $weights): array
    {
        $parts = [];
        $left = $cents;
        $weight = array_sum($weights);
        foreach ($weights as $w) {
            $part = $weight > 0 ? (int) round($left * $w / $weight) : 0;
            $parts[] = $part;
            $left -= $part;
            $weight -= $w;
        }

        return $parts;
    }

    private function collectPayment(TripStop $stop, Driver $driver, array $orders, array $payment, string $uuid, Carbon $at): void
    {
        if (! $driver->can_collect_cash) {
            throw new DeliveryException(__('Sürücünün ödəniş qəbul etmək icazəsi yoxdur.'), 'cash_not_allowed');
        }
        if (! in_array($payment['method'], ['cash', 'card', 'transfer'], true)) {
            throw ValidationException::withMessages(['payment.method' => __('Yanlış ödəniş üsulu.')]);
        }

        $record = Payment::query()->create([
            'client_uuid' => $uuid,
            'order_id' => count($orders) === 1 ? $orders[0]->id : null,
            'trip_id' => $stop->trip_id,
            'driver_id' => $driver->id,
            'customer_id' => $stop->customer_id,
            'amount' => round((float) $payment['amount'], 2),
            'method' => $payment['method'],
            'currency' => $orders[0]->currency ?? 'AZN',
            'reference' => $payment['reference'] ?? null,
            'collected_at' => $at,
        ]);

        $parts = $this->allocate((float) $record->amount, $orders);

        $this->webhooks->dispatch('payment.collected', [
            'id' => $record->id,
            'amount' => (float) $record->amount,
            'method' => $record->method,
            'currency' => $record->currency,
            'customer_code' => $stop->customer?->code,
            'orders' => collect($orders)->map(fn (Order $o, int $i) => ['number' => $o->number, 'source' => $o->source, 'external_id' => $o->external_id, 'amount' => $parts[$i]])->all(),
            'driver_code' => $driver->code,
            'collected_at' => $at->toIso8601String(),
            'rid' => "pay_in:{$record->id}",
            'trip_id' => $record->trip_id,
        ]);
    }

    private function store(UploadedFile $file, string $name): string
    {
        $dir = 'pod/'.$this->current->id().'/'.now()->format('Y/m/d');
        $ext = strtolower($file->guessExtension() ?: 'jpg');

        return Storage::disk('local')->putFileAs($dir, $file, "{$name}.{$ext}");
    }

    private function assertDriverOwnsStop(TripStop $stop, Driver $driver): void
    {
        $trip = $stop->trip;
        if ($trip === null || $trip->driver_id !== $driver->id) {
            throw new DeliveryException(__('Bu dayanacaq sizin reysinizə aid deyil.'), 'forbidden');
        }
        if ($trip->status !== TripStatus::InProgress) {
            throw new DeliveryException(__('Əvvəlcə reysi başladın.'), 'trip_not_started');
        }
    }

    private function distanceTo(TripStop $stop, mixed $lat, mixed $lng): ?int
    {
        if ($stop->lat === null || ! Geo::isValidPoint($lat, $lng)) {
            return null;
        }

        return (int) round(Geo::distance((float) $lat, (float) $lng, $stop->lat, $stop->lng));
    }

    private function assertGeofence(Driver $driver, TripStop $stop, mixed $lat, mixed $lng, ?int $distance): void
    {
        $tenant = $this->current->getOrFail();
        $enforced = (bool) $tenant->setting('delivery.geofence_enforced', true);
        if (! $enforced || $driver->allow_remote_delivery) {
            return;
        }
        if ($distance === null) {
            // The customer has no point on the map (usual for orders from an ERP): there is nothing to compare with, the driver's own position is enough.
            if ($stop->lat === null && Geo::isValidPoint($lat, $lng)) {
                return;
            }
            throw new DeliveryException(__('Lokasiya təyin olunmadı. GPS-i yandırın.'), 'location_required');
        }
        if ($distance > $this->geofenceRadius()) {
            throw new DeliveryException(__('Siz müştəridən :d m uzaqdasınız (icazə: :r m).', ['d' => $distance, 'r' => $this->geofenceRadius()]), 'outside_geofence');
        }
    }

    private function assertSequence(TripStop $stop, Driver $driver): void
    {
        if (! $driver->enforce_sequence) {
            return;
        }
        $earlierOpen = TripStop::query()->where('trip_id', $stop->trip_id)->where('sequence', '<', $stop->sequence)
            ->whereIn('status', [StopStatus::Pending->value, StopStatus::Arrived->value])->exists();
        if ($earlierOpen) {
            throw new DeliveryException(__('Dayanacaqları ardıcıllıqla tamamlayın.'), 'sequence');
        }
    }
}
