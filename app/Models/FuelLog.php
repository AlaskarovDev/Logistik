<?php

namespace App\Models;

use App\Enums\TripStatus;
use App\Services\Costs\TripExpenseFeed;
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
            if ($log->isDirty(['vehicle_id', 'filled_at']) && ! $log->isDirty('trip_id')) {
                $log->trip_id = $log->findTripId();
            }
        });

        static::created(fn (FuelLog $log) => $log->trip_id && $log->amount > 0 ? app(TripExpenseFeed::class)->fuelSaved($log) : null);
        static::updated(function (FuelLog $log) {
            $tripId = $log->getOriginal('trip_id');
            $amount = (float) $log->getOriginal('amount');
            if ($log->trip_id && $log->amount > 0) {
                if ($log->wasChanged(['trip_id', 'amount', 'liters', 'filled_at', 'station', 'payment_method', 'note'])) {
                    app(TripExpenseFeed::class)->fuelSaved($log);
                }
            } elseif ($tripId && $amount > 0) {
                app(TripExpenseFeed::class)->fuelRemoved($log, $tripId, $amount);
            }
        });
        static::deleted(fn (FuelLog $log) => $log->trip_id && $log->amount > 0 ? app(TripExpenseFeed::class)->fuelRemoved($log, $log->trip_id, $log->amount) : null);
    }

    /** The trip the vehicle was on, else its only trip of that day (filled up before leaving or after coming back). */
    private function findTripId(): ?int
    {
        if ($this->vehicle_id === null || $this->filled_at === null) {
            return null;
        }
        $trips = Trip::query()->where('vehicle_id', $this->vehicle_id);
        $running = (clone $trips)->whereIn('status', [TripStatus::InProgress->value, TripStatus::Completed->value])
            ->where('started_at', '<=', $this->filled_at)
            ->where(fn ($q) => $q->whereNull('completed_at')->orWhere('completed_at', '>=', $this->filled_at))
            ->orderByDesc('started_at')->orderByDesc('id')->value('id');
        if ($running) {
            return $running;
        }
        $day = $trips->whereDate('planned_date', $this->filled_at->toDateString())
            ->whereIn('status', [TripStatus::Ready->value, TripStatus::InProgress->value, TripStatus::Completed->value])
            ->orderBy('id')->limit(2)->pluck('id');

        return $day->count() === 1 ? $day->first() : null;
    }

    public function trip(): BelongsTo
    {
        return $this->belongsTo(Trip::class);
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
