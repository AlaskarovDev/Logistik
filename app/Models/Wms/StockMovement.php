<?php

namespace App\Models\Wms;

use App\Models\Item;
use App\Models\Reason;
use App\Models\User;
use App\Support\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphTo;

/** Immutable stock ledger entry. */
class StockMovement extends Model
{
    use BelongsToTenant;

    public const UPDATED_AT = null;

    public const TYPES = [
        'receipt' => 'Qəbul', 'putaway' => 'Yerləşdirmə', 'pick' => 'Yığım', 'ship' => 'Göndəriş',
        'transfer' => 'Köçürmə', 'replenish' => 'Doldurma', 'adjust' => 'Düzəliş', 'count' => 'Sayım',
        'return' => 'Qaytarma', 'status' => 'Status dəyişikliyi',
    ];

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['quantity' => 'float'];
    }

    protected static function booted(): void
    {
        static::updating(fn () => false);
        static::deleting(fn () => false);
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

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function reason(): BelongsTo
    {
        return $this->belongsTo(Reason::class);
    }

    public function reference(): MorphTo
    {
        return $this->morphTo();
    }
}
