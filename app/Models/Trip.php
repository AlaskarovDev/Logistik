<?php

namespace App\Models;

use App\Enums\TripStatus;
use App\Filament\App\Pages\DriverRoster;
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
            'economics' => 'array',
            'state_at_ms' => 'integer',
            'total_weight_kg' => 'float',
            'total_volume_m3' => 'float',
            'peak_weight_kg' => 'float',
            'peak_volume_m3' => 'float',
            'total_boxes' => 'float',
            'total_pallets' => 'float',
            'last_printed_at' => 'datetime',
            'total_amount' => 'decimal:2',
            'cod_amount' => 'decimal:2',
        ];
    }

    protected static function booted(): void
    {
        static::updated(fn (Trip $trip) => app(\App\Services\Push\TripPushNotifier::class)->tripUpdated($trip));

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

    public function region(): BelongsTo
    {
        return $this->belongsTo(Region::class);
    }

    public function removedOrders(): HasMany
    {
        return $this->hasMany(TripRemovedOrder::class)->orderByDesc('id');
    }

    public function stops(): HasMany
    {
        return $this->hasMany(TripStop::class)->orderBy('sequence');
    }

    public function expenses(): HasMany
    {
        return $this->hasMany(TripExpense::class)->orderByDesc('id');
    }

    public function fuelLogs(): HasMany
    {
        return $this->hasMany(FuelLog::class);
    }

    public function orders(): HasMany
    {
        return $this->hasMany(Order::class);
    }

    public function positions(): HasMany
    {
        return $this->hasMany(VehiclePosition::class);
    }

    /**
     * Where the trip is now: the newer of the driver's phone and the
     * vehicle's GPS device.
     *
     * @return array{lat: float, lng: float, seen_at: \Illuminate\Support\Carbon, source: string}|null
     */
    public function livePosition(): ?array
    {
        return collect(['phone' => $this->driver, 'tracker' => $this->vehicle])
            ->filter(fn ($s) => $s?->last_lat !== null && $s->last_seen_at !== null)
            ->map(fn ($s, $source) => ['lat' => $s->last_lat, 'lng' => $s->last_lng, 'seen_at' => $s->last_seen_at, 'source' => $source])
            ->sortByDesc('seen_at')->first();
    }

    /** On the road and the next stop is expected well after the plan. */
    public function isLate(): bool
    {
        $next = $this->status === TripStatus::InProgress ? $this->stops->sortBy('sequence')->first(fn (TripStop $s) => ! $s->status->isDone()) : null;

        return $next?->eta_at && $next->planned_arrival_at
            && $next->eta_at->gt($next->planned_arrival_at->copy()->addMinutes(DriverRoster::LATE_MINUTES));
    }

    /** At the fullest moment: returns are loaded into space that deliveries have freed. */
    public function weightUtilization(): ?float
    {
        $capacity = $this->vehicle?->capacity_kg;

        return $capacity ? round(($this->peak_weight_kg ?? $this->total_weight_kg) / $capacity * 100, 1) : null;
    }

    public function volumeUtilization(): ?float
    {
        $capacity = $this->vehicle?->capacity_m3;

        return $capacity ? round(($this->peak_volume_m3 ?? $this->total_volume_m3) / $capacity * 100, 1) : null;
    }

    /** Estimated fuel for the planned distance from the vehicle's norm (l/100 km). */
    public function fuelEstimate(): ?float
    {
        $norm = $this->vehicle?->fuel_norm_l100;

        return $norm ? round($this->planned_distance_m / 1000 * $norm / 100, 1) : null;
    }

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()->logOnly(['status', 'driver_id', 'vehicle_id', 'planned_date', 'reys_no', 'region_id', 'notes'])->logOnlyDirty()->dontSubmitEmptyLogs();
    }
}
