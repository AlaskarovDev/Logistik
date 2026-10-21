<?php

namespace App\Models;

use App\Support\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

class MaintenanceSchedule extends Model
{
    use BelongsToTenant;

    protected $guarded = ['id'];

    protected $attributes = ['is_active' => true];

    protected function casts(): array
    {
        return ['last_done_at' => 'date', 'is_active' => 'boolean'];
    }

    public function vehicle(): BelongsTo
    {
        return $this->belongsTo(Vehicle::class)->withTrashed();
    }

    public function nextDueDate(): ?Carbon
    {
        if (! $this->interval_days) {
            return null;
        }

        return ($this->last_done_at ?? $this->created_at ?? now())->copy()->startOfDay()->addDays($this->interval_days);
    }

    public function nextDueKm(): ?int
    {
        return $this->interval_km ? (int) ($this->last_done_km ?? 0) + $this->interval_km : null;
    }

    public function isDue(int $currentKm, int $warnDays = 14, int $warnKm = 1000): bool
    {
        if (! $this->is_active) {
            return false;
        }
        $date = $this->nextDueDate();
        $km = $this->nextDueKm();

        return ($date !== null && $date->lte(now()->addDays($warnDays)))
            || ($km !== null && $currentKm >= $km - $warnKm);
    }
}
