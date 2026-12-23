<?php

namespace App\Models;

use App\Models\Concerns\HasExternalReference;
use App\Support\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Spatie\Activitylog\LogOptions;
use Spatie\Activitylog\Traits\LogsActivity;

class Item extends Model
{
    use BelongsToTenant, HasExternalReference, LogsActivity, SoftDeletes;

    protected $guarded = ['id'];

    protected $attributes = ['is_active' => true, 'source' => 'manual', 'unit' => 'ədəd', 'weight_kg' => 0, 'volume_m3' => 0];

    protected function casts(): array
    {
        return [
            'weight_kg' => 'float',
            'volume_m3' => 'float',
            'price' => 'decimal:4',
            'vat_rate' => 'decimal:2',
            'track_lots' => 'boolean',
            'track_expiry' => 'boolean',
            'track_serials' => 'boolean',
            'is_active' => 'boolean',
            'requires_cold' => 'boolean',
            'qty_per_pallet' => 'float',
        ];
    }

    public function units(): HasMany
    {
        return $this->hasMany(ItemUnit::class);
    }

    /** Base units contained in one $unit (1 for the base unit). */
    public function factorFor(?string $unit): float
    {
        if ($unit === null || $unit === $this->unit) {
            return 1.0;
        }

        $match = $this->relationLoaded('units')
            ? $this->units->firstWhere('unit', $unit)
            : $this->units()->where('unit', $unit)->first();

        return $match ? (float) $match->factor : 1.0;
    }

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()->logAll()->logOnlyDirty()->logExcept(['updated_at'])->dontSubmitEmptyLogs();
    }
}
