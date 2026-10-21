<?php

namespace App\Http\Resources;

use App\Models\OrderLine;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin OrderLine */
class OrderLineResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'line_no' => $this->line_no,
            'external_line_id' => $this->external_line_id,
            'sku' => $this->sku,
            'name' => $this->name,
            'unit' => $this->unit,
            'quantity' => $this->quantity,
            'unit_price' => $this->unit_price,
            'discount' => $this->discount,
            'amount' => $this->amount,
            'weight_kg' => $this->weight_kg,
            'volume_m3' => $this->volume_m3,
            'picked_qty' => $this->picked_qty,
            'delivered_qty' => $this->delivered_qty,
            'returned_qty' => $this->returned_qty,
            'lot_no' => $this->lot_no,
        ];
    }
}
