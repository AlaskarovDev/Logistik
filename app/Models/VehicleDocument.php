<?php

namespace App\Models;

use App\Support\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Spatie\Activitylog\LogOptions;
use Spatie\Activitylog\Traits\LogsActivity;

class VehicleDocument extends Model
{
    use BelongsToTenant, LogsActivity;

    public const TYPES = [
        'insurance' => 'Sığorta',
        'inspection' => 'Texniki baxış',
        'registration' => 'Qeydiyyat şəhadətnaməsi',
        'permit' => 'İcazə / lisenziya',
        'other' => 'Digər',
    ];

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['issued_at' => 'date', 'expires_at' => 'date'];
    }

    public function vehicle(): BelongsTo
    {
        return $this->belongsTo(Vehicle::class)->withTrashed();
    }

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()->logOnly(['vehicle_id', 'type', 'number', 'expires_at'])->logOnlyDirty();
    }
}
