<?php

namespace App\Models;

use App\Enums\StopStatus;
use App\Support\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;

class TripStop extends Model
{
    use BelongsToTenant;

    protected $guarded = ['id'];

    protected $attributes = ['status' => 'pending', 'service_minutes' => 10, 'distance_from_prev_m' => 0, 'duration_from_prev_s' => 0];

    protected function casts(): array
    {
        return [
            'status' => StopStatus::class,
            'lat' => 'float',
            'lng' => 'float',
            'arrival_lat' => 'float',
            'arrival_lng' => 'float',
            'planned_arrival_at' => 'datetime',
            'eta_at' => 'datetime',
            'arrived_at' => 'datetime',
            'completed_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::creating(function (TripStop $stop) {
            $stop->tracking_token ??= Str::random(32);
        });
    }

    public function trip(): BelongsTo
    {
        return $this->belongsTo(Trip::class);
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class)->withTrashed();
    }

    public function orders(): HasMany
    {
        return $this->hasMany(Order::class);
    }
}
