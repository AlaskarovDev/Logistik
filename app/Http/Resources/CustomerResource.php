<?php

namespace App\Http\Resources;

use App\Models\Customer;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin Customer */
class CustomerResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'source' => $this->source,
            'external_id' => $this->external_id,
            'code' => $this->code,
            'name' => $this->name,
            'legal_name' => $this->legal_name,
            'tax_id' => $this->tax_id,
            'phone' => $this->phone,
            'email' => $this->email,
            'contact_person' => $this->contact_person,
            'address' => $this->address,
            'city' => $this->city,
            'district' => $this->district,
            'lat' => $this->lat,
            'lng' => $this->lng,
            'zone_id' => $this->zone_id,
            'delivery_days' => $this->delivery_days,
            'window_from' => $this->window_from,
            'window_to' => $this->window_to,
            'service_minutes' => $this->service_minutes,
            'payment_terms' => $this->payment_terms,
            'credit_limit' => $this->credit_limit !== null ? (float) $this->credit_limit : null,
            'is_active' => $this->is_active,
            'updated_at' => $this->updated_at?->toIso8601String(),
        ];
    }
}
