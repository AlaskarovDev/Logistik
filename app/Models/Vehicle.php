<?php

namespace App\Models;

use App\Enums\VehicleType;
use App\Models\Concerns\HasExternalReference;
use App\Support\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;
use Spatie\Activitylog\LogOptions;
use Spatie\Activitylog\Traits\LogsActivity;

class Vehicle extends Model
{
    use BelongsToTenant, HasExternalReference, LogsActivity, SoftDeletes;

    /** Written by the GPS device, not by people: kept out of forms and the audit log. */
    public const TELEMETRY = ['last_lat', 'last_lng', 'last_speed_kmh', 'last_seen_at', 'last_temp_c', 'last_temp_at', 'temp_breach_since', 'temp_alerted_at'];

    protected $guarded = ['id', ...self::TELEMETRY];

    protected $attributes = ['is_active' => true, 'type' => 'van', 'source' => 'manual', 'capacity_kg' => 0, 'capacity_m3' => 0, 'is_refrigerated' => false];

    protected function casts(): array
    {
        return [
            'type' => VehicleType::class,
            'capacity_kg' => 'float',
            'capacity_m3' => 'float',
            'fuel_norm_l100' => 'float',
            'cost_per_km' => 'float',
            'is_refrigerated' => 'boolean',
            'is_active' => 'boolean',
            'insurance_expires_at' => 'date',
            'inspection_expires_at' => 'date',
            'last_lat' => 'float',
            'last_lng' => 'float',
            'last_speed_kmh' => 'float',
            'last_seen_at' => 'datetime',
            'last_temp_c' => 'float',
            'last_temp_at' => 'datetime',
            'temp_min_c' => 'float',
            'temp_max_c' => 'float',
            'temp_breach_since' => 'datetime',
            'temp_alerted_at' => 'datetime',
        ];
    }

    public function region(): BelongsTo
    {
        return $this->belongsTo(Region::class);
    }

    public function warehouse(): BelongsTo
    {
        return $this->belongsTo(Warehouse::class);
    }

    public function label(): string
    {
        return trim($this->plate.' '.($this->name ? "({$this->name})" : ''));
    }

    public function isOnline(): bool
    {
        return $this->last_seen_at !== null && $this->last_seen_at->gt(now()->subMinutes(10));
    }

    public function temperatureOutOfRange(): bool
    {
        return $this->last_temp_c !== null
            && (($this->temp_min_c !== null && $this->last_temp_c < $this->temp_min_c) || ($this->temp_max_c !== null && $this->last_temp_c > $this->temp_max_c));
    }

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()->logAll()->logOnlyDirty()->logExcept(['updated_at', ...self::TELEMETRY])->dontSubmitEmptyLogs();
    }
}
