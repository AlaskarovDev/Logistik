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

    protected $guarded = ['id'];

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

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()->logAll()->logOnlyDirty()->logExcept(['updated_at'])->dontSubmitEmptyLogs();
    }
}
