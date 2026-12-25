<?php

namespace App\Services\Delivery;

use App\Models\Order;
use App\Models\ProofOfDelivery;
use App\Models\Trip;
use App\Models\TripStop;

/** Who is delivering an order, and the proof: the "delivery" block of order webhooks. */
class OrderDeliveryInfo
{
    /**
     * Always read fresh: the order's loaded relations may belong to the trip it has just left.
     *
     * @return array{at_ms: int, trip: array|null, driver: array|null, plate: string|null, tracking_url: string|null, receiver: string|null, pod: list<array>}
     */
    public function for(Order $order): array
    {
        $trip = $order->trip_id ? Trip::query()->with(['driver', 'vehicle'])->find($order->trip_id) : null;
        $stop = $trip && $order->trip_stop_id ? TripStop::query()->find($order->trip_stop_id) : null;
        $proofs = $stop
            ? ProofOfDelivery::query()->where('trip_stop_id', $stop->id)->orderBy('id')->get()
                ->filter(fn (ProofOfDelivery $p) => in_array($order->id, $p->order_ids ?? [], true))->values()
            : collect();

        return [
            'at_ms' => $order->state_at_ms ?? $order->updated_at->getTimestampMs(),
            'trip' => $trip ? ['id' => $trip->id, 'number' => $trip->number] : null,
            'driver' => $trip?->driver ? ['code' => $trip->driver->code, 'name' => $trip->driver->name] : null,
            'plate' => $trip?->vehicle?->plate,
            'tracking_url' => $stop?->tracking_token ? route('track', $stop->tracking_token) : null,
            'receiver' => $proofs->last()?->recipient_name,
            'pod' => $proofs->map(fn (ProofOfDelivery $p) => [
                'id' => $p->id,
                'signature' => $p->signature_path !== null,
                'photos' => count($p->photo_paths ?? []),
                'at' => $p->occurred_at->toIso8601String(),
            ])->all(),
        ];
    }
}
