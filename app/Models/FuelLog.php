<?php

namespace App\Models;

use App\Support\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Spatie\Activitylog\LogOptions;
use Spatie\Activitylog\Traits\LogsActivity;

class FuelLog extends Model
{
    use BelongsToTenant, LogsActivity;

    protected $guarded = ['id'];

    protected $attributes = ['full_tank' => true, 'amount' => 0];

    protected function casts(): array
    {
        return [
            'filled_at' => 'datetime',
            'liters' => 'float',
            'amount' => 'float',
            'price_per_liter' => 'float',
            'full_tank' => 'boolean',
        ];
    }

    protected static function booted(): void
    {
        static::saving(function (FuelLog $log) {
            $log->price_per_liter = $log->liters > 0 && $log->amount > 0 ? round($log->amount / $log->liters, 4) : null;
        });
    }

    public function vehicle(): BelongsTo
    {
        return $this->belongsTo(Vehicle::class)->withTrashed();
    }

    public function driver(): BelongsTo
    {
        return $this->belongsTo(Driver::class)->withTrashed();
    }

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()->logOnly(['vehicle_id', 'liters', 'amount', 'odometer_km', 'filled_at'])->logOnlyDirty();
    }
}
