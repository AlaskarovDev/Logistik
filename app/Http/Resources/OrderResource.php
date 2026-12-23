<?php

namespace App\Http\Resources;

use App\Models\Order;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin Order */
class OrderResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'source' => $this->source,
            'external_id' => $this->external_id,
            'number' => $this->number,
            'waybill_no' => $this->waybill_no,
            'salesman_code' => $this->salesman_code,
            'region_code' => $this->whenLoaded('region', fn () => $this->region?->code),
            'type' => $this->type->value,
            'status' => $this->status->value,
            'status_label' => $this->status->getLabel(),
            'customer' => $this->whenLoaded('customer', fn () => [
                'id' => $this->customer->id,
                'code' => $this->customer->code,
                'external_id' => $this->customer->external_id,
                'name' => $this->customer->name,
            ]),
            'warehouse_code' => $this->whenLoaded('warehouse', fn () => $this->warehouse?->code),
            'order_date' => $this->order_date?->toDateString(),
            'delivery_date' => $this->delivery_date?->toDateString(),
            'window_from' => $this->window_from,
            'window_to' => $this->window_to,
            'priority' => $this->priority,
            'payment_method' => $this->payment_method->value,
            'cod_amount' => (float) $this->cod_amount,
            'total_amount' => (float) $this->total_amount,
            'delivery_fee' => $this->delivery_fee !== null ? (float) $this->delivery_fee : null,
            'currency' => $this->currency,
            'total_qty' => $this->total_qty,
            'total_weight_kg' => $this->total_weight_kg,
            'total_volume_m3' => $this->total_volume_m3,
            'total_boxes' => $this->total_boxes,
            'ship_to' => [
                'name' => $this->ship_to_name,
                'address' => $this->ship_to_address,
                'phone' => $this->ship_to_phone,
                'lat' => $this->lat,
                'lng' => $this->lng,
            ],
            'notes' => $this->notes,
            'trip_id' => $this->trip_id,
            'delivered_at' => $this->delivered_at?->toIso8601String(),
            'failed_reason' => $this->whenLoaded('failedReason', fn () => $this->failedReason ? [
                'code' => $this->failedReason->code,
                'name' => $this->failedReason->name,
            ] : null),
            'lines' => OrderLineResource::collection($this->whenLoaded('lines')),
            'meta' => $this->meta,
            'created_at' => $this->created_at?->toIso8601String(),
            'updated_at' => $this->updated_at?->toIso8601String(),
        ];
    }
}
