<?php

namespace App\Models\Wms;

use App\Models\Item;
use App\Support\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CountLine extends Model
{
    use BelongsToTenant;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['expected_qty' => 'float', 'counted_qty' => 'float', 'counted_at' => 'datetime'];
    }

    public function session(): BelongsTo
    {
        return $this->belongsTo(CountSession::class, 'count_session_id');
    }

    public function location(): BelongsTo
    {
        return $this->belongsTo(Location::class);
    }

    public function item(): BelongsTo
    {
        return $this->belongsTo(Item::class)->withTrashed();
    }

    public function lot(): BelongsTo
    {
        return $this->belongsTo(Lot::class);
    }

    public function difference(): ?float
    {
        return $this->counted_qty === null ? null : round($this->counted_qty - $this->expected_qty, 3);
    }
}
