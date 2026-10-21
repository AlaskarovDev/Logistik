<?php

namespace App\Models\Wms;

use App\Models\Item;
use App\Models\Warehouse;
use App\Support\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Quantity of one item / lot / status in one location, in the item's base unit. */
class StockLevel extends Model
{
    use BelongsToTenant;

    public const STATUSES = [
        'available' => 'Satışa yararlı',
        'qc' => 'Keyfiyyət yoxlaması',
        'damaged' => 'Zədəli',
        'blocked' => 'Bloklanıb',
    ];

    protected $guarded = ['id'];

    protected $attributes = ['status' => 'available', 'quantity' => 0, 'reserved_qty' => 0];

    protected function casts(): array
    {
        return ['quantity' => 'float', 'reserved_qty' => 'float'];
    }

    public function item(): BelongsTo
    {
        return $this->belongsTo(Item::class)->withTrashed();
    }

    public function lot(): BelongsTo
    {
        return $this->belongsTo(Lot::class);
    }

    public function location(): BelongsTo
    {
        return $this->belongsTo(Location::class);
    }

    public function warehouse(): BelongsTo
    {
        return $this->belongsTo(Warehouse::class)->withTrashed();
    }

    public function freeQty(): float
    {
        return round($this->quantity - $this->reserved_qty, 3);
    }
}
