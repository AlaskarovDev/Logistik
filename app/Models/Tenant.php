<?php

namespace App\Models;

use App\Support\Modules;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Spatie\Activitylog\LogOptions;
use Spatie\Activitylog\Traits\LogsActivity;

class Tenant extends Model
{
    use LogsActivity;

    protected $guarded = ['id'];

    protected $attributes = ['is_active' => true];

    protected function casts(): array
    {
        return [
            'modules' => 'array',
            'settings' => 'array',
            'license_expires_at' => 'date',
            'is_active' => 'boolean',
        ];
    }

    public function users(): HasMany
    {
        return $this->hasMany(User::class);
    }

    public function isLicenseValid(): bool
    {
        return $this->is_active
            && ($this->license_expires_at === null || $this->license_expires_at->endOfDay()->isFuture());
    }

    public function hasModule(string $module): bool
    {
        if (! $this->isLicenseValid()) {
            return false;
        }

        return $module === Modules::CORE || in_array($module, $this->modules ?? [], true);
    }

    public function setting(string $key, mixed $default = null): mixed
    {
        return data_get($this->settings, $key, $default);
    }

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()->logAll()->logOnlyDirty()->logExcept(['updated_at']);
    }
}
