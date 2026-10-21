<?php

namespace App\Models;

use App\Enums\WarehouseType;
use App\Models\Concerns\HasExternalReference;
use App\Support\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Spatie\Activitylog\LogOptions;
use Spatie\Activitylog\Traits\LogsActivity;

class Warehouse extends Model
{
    use BelongsToTenant, HasExternalReference, LogsActivity, SoftDeletes;

    protected $guarded = ['id'];

    protected $attributes = ['is_active' => true, 'type' => 'distribution', 'source' => 'manual'];

    protected function casts(): array
    {
        return [
            'type' => WarehouseType::class,
            'lat' => 'float',
            'lng' => 'float',
            'is_active' => 'boolean',
        ];
    }

    public function hasLocation(): bool
    {
        return $this->lat !== null && $this->lng !== null;
    }

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()->logAll()->logOnlyDirty()->logExcept(['updated_at'])->dontSubmitEmptyLogs();
    }
}
