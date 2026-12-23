<?php

namespace App\Models;

use App\Support\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Spatie\Activitylog\LogOptions;
use Spatie\Activitylog\Traits\LogsActivity;

/**
 * A GPS monitoring platform that is polled for vehicle positions.
 * Credentials live in the encrypted "settings" and never leave the server.
 */
class TrackerConnection extends Model
{
    use BelongsToTenant, LogsActivity;

    public const DRIVERS = ['wialon' => 'Wialon (Hosting / Local)'];

    protected $guarded = ['id', 'last_sync_at', 'last_status', 'last_error'];

    protected $hidden = ['settings'];

    protected $attributes = ['is_active' => true, 'interval_minutes' => 2, 'driver' => 'wialon'];

    protected function casts(): array
    {
        return ['settings' => 'encrypted:array', 'is_active' => 'boolean', 'last_sync_at' => 'datetime'];
    }

    public function setting(string $key, mixed $default = null): mixed
    {
        return data_get($this->settings, $key) ?? $default;
    }

    public function isDue(): bool
    {
        // A few seconds of slack, so a job that ran late does not skip a minute.
        return $this->is_active && ($this->last_sync_at === null || $this->last_sync_at->lte(now()->subMinutes($this->interval_minutes)->addSeconds(20)));
    }

    public function getActivitylogOptions(): LogOptions
    {
        // Settings (credentials) are deliberately not logged.
        return LogOptions::defaults()->logOnly(['name', 'driver', 'interval_minutes', 'is_active'])->logOnlyDirty()->dontSubmitEmptyLogs();
    }
}
