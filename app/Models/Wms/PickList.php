<?php

namespace App\Models\Wms;

use App\Models\Trip;
use App\Models\User;
use App\Models\Warehouse;
use App\Support\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** A wave of pick tasks, normally one per trip (route-driven picking). */
class PickList extends Model
{
    use BelongsToTenant;

    public const STATUSES = [
        'open' => 'Açıq', 'in_progress' => 'Yığılır', 'picked' => 'Yığılıb', 'loaded' => 'Yüklənib', 'cancelled' => 'Ləğv edilib',
    ];

    protected $guarded = ['id', 'status'];

    protected $attributes = ['status' => 'open'];

    protected function casts(): array
    {
        return ['picked_at' => 'datetime', 'loaded_at' => 'datetime'];
    }

    public function warehouse(): BelongsTo
    {
        return $this->belongsTo(Warehouse::class)->withTrashed();
    }

    public function wave(): BelongsTo
    {
        return $this->belongsTo(Wave::class);
    }

    public function trip(): BelongsTo
    {
        return $this->belongsTo(Trip::class);
    }

    public function staging(): BelongsTo
    {
        return $this->belongsTo(Location::class, 'staging_location_id');
    }

    public function tasks(): HasMany
    {
        return $this->hasMany(WarehouseTask::class)->orderBy('sequence')->orderBy('id');
    }

    public function assignee(): BelongsTo
    {
        return $this->belongsTo(User::class, 'assigned_to');
    }
}
