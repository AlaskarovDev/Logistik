<?php

namespace App\Http\Resources;

use App\Models\Item;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin Item */
class ItemResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'source' => $this->source,
            'external_id' => $this->external_id,
            'sku' => $this->sku,
            'name' => $this->name,
            'barcode' => $this->barcode,
            'category' => $this->category,
            'brand' => $this->brand,
            'unit' => $this->unit,
            'weight_kg' => $this->weight_kg,
            'volume_m3' => $this->volume_m3,
            'price' => $this->price !== null ? (float) $this->price : null,
            'vat_rate' => $this->vat_rate !== null ? (float) $this->vat_rate : null,
            'track_lots' => $this->track_lots,
            'track_expiry' => $this->track_expiry,
            'track_serials' => $this->track_serials,
            'shelf_life_days' => $this->shelf_life_days,
            'requires_cold' => $this->requires_cold,
            'qty_per_pallet' => $this->qty_per_pallet,
            'units' => $this->whenLoaded('units', fn () => $this->units->map(fn ($u) => [
                'unit' => $u->unit, 'factor' => $u->factor, 'barcode' => $u->barcode,
            ])->values()),
            'is_active' => $this->is_active,
            'updated_at' => $this->updated_at?->toIso8601String(),
        ];
    }
}
