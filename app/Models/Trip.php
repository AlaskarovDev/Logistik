<?php

namespace App\Models;

use App\Enums\TripStatus;
use App\Support\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Spatie\Activitylog\LogOptions;
use Spatie\Activitylog\Traits\LogsActivity;

class Trip extends Model
{
    use BelongsToTenant, LogsActivity;

    protected $guarded = ['id', 'status'];

    protected $attributes = ['status' => 'draft'];

    protected function casts(): array
    {
        return [
            'status' => TripStatus::class,
            'planned_date' => 'date',
            'planned_start_at' => 'datetime',
            'planned_end_at' => 'datetime',
            'dispatched_at' => 'datetime',
            'started_at' => 'datetime',
            'completed_at' => 'datetime',
            'route_geometry' => 'array',
            'total_weight_kg' => 'float',
            'total_volume_m3' => 'float',
            'total_amount' => 'decimal:2',
            'cod_amount' => 'decimal:2',
        ];
    }

    protected static function booted(): void
    {
        // Odometer readings reported by the driver advance the vehicle's odometer.
        static::saved(function (Trip $trip): void {
            if ($trip->wasChanged(['start_odometer_km', 'end_odometer_km']) && $trip->vehicle_id) {
                app(\App\Services\Fleet\FleetService::class)->updateOdometer(
                    Vehicle::query()->find($trip->vehicle_id),
                    max((int) $trip->start_odometer_km, (int) $trip->end_odometer_km) ?: null,
                );
            }
        });
    }

    public function warehouse(): BelongsTo
    {
        return $this->belongsTo(Warehouse::class)->withTrashed();
    }

    public function driver(): BelongsTo
    {
        return $this->belongsTo(Driver::class)->withTrashed();
    }

    public function vehicle(): BelongsTo
    {
        return $this->belongsTo(Vehicle::class)->withTrashed();
    }

    public function stops(): HasMany
    {
        return $this->hasMany(TripStop::class)->orderBy('sequence');
    }

    public function orders(): HasMany
    {
        return $this->hasMany(Order::class);
    }

    public function weightUtilization(): ?float
    {
        $capacity = $this->vehicle?->capacity_kg;

        return $capacity ? round($this->total_weight_kg / $capacity * 100, 1) : null;
    }

    public function volumeUtilization(): ?float
    {
        $capacity = $this->vehicle?->capacity_m3;

        return $capacity ? round($this->total_volume_m3 / $capacity * 100, 1) : null;
    }

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()->logOnly(['status', 'driver_id', 'vehicle_id', 'planned_date', 'notes'])->logOnlyDirty()->dontSubmitEmptyLogs();
    }
}
