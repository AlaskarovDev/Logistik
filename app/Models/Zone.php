<?php

namespace App\Models;

use App\Support\Geo\Geo;
use App\Support\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Spatie\Activitylog\LogOptions;
use Spatie\Activitylog\Traits\LogsActivity;

class Zone extends Model
{
    use BelongsToTenant, LogsActivity;

    protected $guarded = ['id'];

    protected $attributes = ['is_active' => true, 'priority' => 0, 'color' => '#0ea5e9'];

    protected function casts(): array
    {
        return [
            'polygon' => 'array',
            'units' => 'array',
            'delivery_days' => 'array',
            'is_active' => 'boolean',
            'priority' => 'integer',
        ];
    }

    public function warehouse(): BelongsTo
    {
        return $this->belongsTo(Warehouse::class);
    }

    public function drivers(): BelongsToMany
    {
        return $this->belongsToMany(Driver::class, 'zone_driver');
    }

    public function vehicles(): BelongsToMany
    {
        return $this->belongsToMany(Vehicle::class, 'zone_vehicle');
    }

    public function customers(): HasMany
    {
        return $this->hasMany(Customer::class);
    }

    public function contains(float $lat, float $lng): bool
    {
        return $this->polygon !== null && Geo::geometryContains($this->polygon, $lat, $lng);
    }

    /** The active zone containing a point; higher priority wins on overlap. */
    public static function locate(?float $lat, ?float $lng): ?self
    {
        if ($lat === null || $lng === null) {
            return null;
        }

        return static::query()->where('is_active', true)->whereNotNull('polygon')
            ->orderByDesc('priority')->orderBy('id')->get()
            ->first(fn (self $zone) => $zone->contains($lat, $lng));
    }

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()->logOnly(['name', 'code', 'warehouse_id', 'delivery_days', 'is_active', 'priority'])->logOnlyDirty();
    }
}
