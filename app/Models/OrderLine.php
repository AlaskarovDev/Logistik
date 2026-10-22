<?php

namespace App\Models;

use App\Support\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class OrderLine extends Model
{
    use BelongsToTenant;

    protected $guarded = ['id'];

    protected $attributes = ['unit_factor' => 1, 'unit_price' => 0, 'discount' => 0, 'amount' => 0, 'weight_kg' => 0, 'volume_m3' => 0, 'boxes' => 0];

    protected function casts(): array
    {
        return [
            'quantity' => 'float',
            'unit_factor' => 'float',
            'unit_price' => 'float',
            'discount' => 'float',
            'amount' => 'float',
            'weight_kg' => 'float',
            'volume_m3' => 'float',
            'boxes' => 'float',
            'picked_qty' => 'float',
            'delivered_qty' => 'float',
            'returned_qty' => 'float',
        ];
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    public function item(): BelongsTo
    {
        return $this->belongsTo(Item::class)->withTrashed();
    }

    public function reason(): BelongsTo
    {
        return $this->belongsTo(Reason::class);
    }

    /** Quantity in the item's base unit. */
    public function baseQuantity(): float
    {
        return round($this->quantity * ($this->unit_factor ?: 1), 6);
    }
}
