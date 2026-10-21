<?php

namespace App\Models\Wms;

use App\Models\Item;
use App\Models\OrderLine;
use App\Models\User;
use App\Support\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class WarehouseTask extends Model
{
    use BelongsToTenant;

    public const TYPES = ['putaway' => 'Yerləşdirmə', 'pick' => 'Yığım', 'replenish' => 'Doldurma', 'move' => 'Köçürmə'];

    public const STATUSES = ['open' => 'Açıq', 'in_progress' => 'İcrada', 'done' => 'Tamamlanıb', 'short' => 'Çatışmazlıq', 'cancelled' => 'Ləğv edilib'];

    protected $guarded = ['id'];

    protected $attributes = ['status' => 'open', 'done_qty' => 0, 'sequence' => 0];

    protected function casts(): array
    {
        return ['quantity' => 'float', 'done_qty' => 'float', 'completed_at' => 'datetime'];
    }

    public function item(): BelongsTo
    {
        return $this->belongsTo(Item::class)->withTrashed();
    }

    public function lot(): BelongsTo
    {
        return $this->belongsTo(Lot::class);
    }

    public function fromLocation(): BelongsTo
    {
        return $this->belongsTo(Location::class, 'from_location_id');
    }

    public function toLocation(): BelongsTo
    {
        return $this->belongsTo(Location::class, 'to_location_id');
    }

    public function pickList(): BelongsTo
    {
        return $this->belongsTo(PickList::class);
    }

    public function orderLine(): BelongsTo
    {
        return $this->belongsTo(OrderLine::class);
    }

    public function receipt(): BelongsTo
    {
        return $this->belongsTo(Receipt::class);
    }

    public function assignee(): BelongsTo
    {
        return $this->belongsTo(User::class, 'assigned_to');
    }

    public function isOpen(): bool
    {
        return in_array($this->status, ['open', 'in_progress'], true);
    }
}
