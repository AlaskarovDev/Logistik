<?php

namespace App\Models\Wms;

use App\Models\Item;
use App\Support\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ReceiptLine extends Model
{
    use BelongsToTenant;

    protected $guarded = ['id'];

    protected $attributes = ['expected_qty' => 0, 'received_qty' => 0, 'damaged_qty' => 0];

    protected function casts(): array
    {
        return ['expected_qty' => 'float', 'received_qty' => 'float', 'damaged_qty' => 'float', 'expiry_date' => 'date'];
    }

    public function receipt(): BelongsTo
    {
        return $this->belongsTo(Receipt::class);
    }

    public function item(): BelongsTo
    {
        return $this->belongsTo(Item::class)->withTrashed();
    }
}
