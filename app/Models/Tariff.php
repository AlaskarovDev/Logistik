<?php

namespace App\Models;

use App\Support\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Spatie\Activitylog\LogOptions;
use Spatie\Activitylog\Traits\LogsActivity;

/** What a customer pays for a delivery. The most specific valid tariff applies. */
class Tariff extends Model
{
    use BelongsToTenant, LogsActivity;

    protected $guarded = ['id'];

    protected $attributes = ['is_active' => true, 'base_fee' => 0, 'per_kg' => 0, 'per_m3' => 0, 'per_pallet' => 0, 'cold_surcharge_pct' => 0];

    protected function casts(): array
    {
        return [
            'base_fee' => 'float', 'per_kg' => 'float', 'per_m3' => 'float', 'per_pallet' => 'float',
            'cold_surcharge_pct' => 'float', 'min_fee' => 'float', 'free_from_amount' => 'float',
            'valid_from' => 'date', 'valid_until' => 'date', 'is_active' => 'boolean',
        ];
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class)->withTrashed();
    }

    public function zone(): BelongsTo
    {
        return $this->belongsTo(Zone::class);
    }

    public function region(): BelongsTo
    {
        return $this->belongsTo(Region::class);
    }

    public function fee(Order $order): float
    {
        if ($this->free_from_amount !== null && (float) $order->total_amount >= $this->free_from_amount) {
            return 0.0;
        }
        $fee = $this->base_fee + $order->total_weight_kg * $this->per_kg
            + $order->total_volume_m3 * $this->per_m3 + $order->total_pallets * $this->per_pallet;
        if ($order->requires_cold) {
            $fee *= 1 + $this->cold_surcharge_pct / 100;
        }

        return round(max($fee, $this->min_fee ?? 0), 2);
    }

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()->logAll()->logOnlyDirty()->logExcept(['updated_at'])->dontSubmitEmptyLogs();
    }
}
