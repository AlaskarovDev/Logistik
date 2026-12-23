<?php

namespace App\Models;

use App\Models\Concerns\HasExternalReference;
use App\Support\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Spatie\Activitylog\LogOptions;
use Spatie\Activitylog\Traits\LogsActivity;

class Driver extends Model
{
    use BelongsToTenant, HasExternalReference, LogsActivity, SoftDeletes;

    protected $guarded = ['id', 'last_lat', 'last_lng', 'last_seen_at', 'last_battery', 'last_is_mock'];

    protected $attributes = [
        'is_active' => true, 'source' => 'manual', 'shift_start' => '08:00', 'shift_end' => '19:00',
        'can_collect_cash' => true, 'allow_remote_delivery' => false, 'enforce_sequence' => false,
        'require_inspection' => true, 'track_location' => true,
    ];

    protected function casts(): array
    {
        return [
            'license_expires_at' => 'date',
            'can_collect_cash' => 'boolean',
            'allow_remote_delivery' => 'boolean',
            'enforce_sequence' => 'boolean',
            'require_inspection' => 'boolean',
            'track_location' => 'boolean',
            'is_active' => 'boolean',
            'pay_per_trip' => 'float',
            'pay_per_stop' => 'float',
            'pay_per_km' => 'float',
            'last_is_mock' => 'boolean',
            'last_lat' => 'float',
            'last_lng' => 'float',
            'last_seen_at' => 'datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function region(): BelongsTo
    {
        return $this->belongsTo(Region::class);
    }

    public function warehouse(): BelongsTo
    {
        return $this->belongsTo(Warehouse::class);
    }

    public function defaultVehicle(): BelongsTo
    {
        return $this->belongsTo(Vehicle::class, 'default_vehicle_id');
    }

    public function trips(): HasMany
    {
        return $this->hasMany(Trip::class);
    }

    public function isOnline(): bool
    {
        return $this->last_seen_at !== null && $this->last_seen_at->gt(now()->subMinutes(10));
    }

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()->logExcept(['last_lat', 'last_lng', 'last_seen_at', 'last_battery', 'last_is_mock', 'updated_at'])
            ->logAll()->logOnlyDirty()->dontSubmitEmptyLogs();
    }
}
