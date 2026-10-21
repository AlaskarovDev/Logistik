<?php

namespace App\Models\Wms;

use App\Models\Warehouse;
use App\Support\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Location extends Model
{
    use BelongsToTenant;

    public const TYPES = [
        'receiving' => 'Qəbul zonası',
        'storage' => 'Saxlama (rezerv)',
        'pick' => 'Yığım rəfi',
        'staging' => 'Göndərişə hazırlıq',
        'shipping' => 'Yükləmə rampası',
        'quarantine' => 'Karantin / QC',
        'returns' => 'Qaytarma',
        'damaged' => 'Zədəli mallar',
    ];

    protected $guarded = ['id'];

    protected $attributes = ['type' => 'storage', 'is_pickable' => true, 'is_active' => true, 'walk_sequence' => 0];

    protected function casts(): array
    {
        return ['is_pickable' => 'boolean', 'is_active' => 'boolean', 'max_weight_kg' => 'float'];
    }

    protected static function booted(): void
    {
        static::saving(fn (Location $location) => $location->barcode = $location->barcode ?: $location->code);
    }

    public function warehouse(): BelongsTo
    {
        return $this->belongsTo(Warehouse::class);
    }

    public function stock(): HasMany
    {
        return $this->hasMany(StockLevel::class);
    }

    public function pickFaces(): HasMany
    {
        return $this->hasMany(LocationItem::class);
    }

    public function typeLabel(): string
    {
        return __(self::TYPES[$this->type] ?? $this->type);
    }
}
