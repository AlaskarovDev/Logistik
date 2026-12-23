<?php

namespace App\Models\Wms;

use App\Models\Order;
use App\Support\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A labelled box or pallet of an order, identified by its SSCC. */
class Package extends Model
{
    use BelongsToTenant;

    public const TYPES = ['box' => 'Qutu', 'pallet' => 'Palet'];

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['contents' => 'array', 'loaded_at' => 'datetime', 'weight_kg' => 'float'];
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }
}
