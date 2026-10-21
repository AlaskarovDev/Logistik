<?php

namespace App\Models;

use App\Support\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Spatie\Activitylog\LogOptions;
use Spatie\Activitylog\Traits\LogsActivity;

class WorkOrder extends Model
{
    use BelongsToTenant, LogsActivity;

    public const TYPES = [
        'service' => 'Planlı servis',
        'repair' => 'Təmir',
        'tires' => 'Təkərlər',
        'inspection' => 'Baxış',
        'other' => 'Digər',
    ];

    public const STATUSES = [
        'planned' => 'Planlaşdırılıb',
        'in_progress' => 'İcrada',
        'done' => 'Tamamlanıb',
        'cancelled' => 'Ləğv edilib',
    ];

    protected $guarded = ['id'];

    protected $attributes = ['type' => 'service', 'status' => 'planned'];

    protected function casts(): array
    {
        return ['scheduled_at' => 'date', 'completed_at' => 'datetime', 'cost' => 'float'];
    }

    public function vehicle(): BelongsTo
    {
        return $this->belongsTo(Vehicle::class)->withTrashed();
    }

    public function schedule(): BelongsTo
    {
        return $this->belongsTo(MaintenanceSchedule::class, 'maintenance_schedule_id');
    }

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()->logOnly(['status', 'title', 'cost', 'odometer_km'])->logOnlyDirty();
    }
}
