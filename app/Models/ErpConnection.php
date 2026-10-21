<?php

namespace App\Models;

use App\Support\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Spatie\Activitylog\LogOptions;
use Spatie\Activitylog\Traits\LogsActivity;

/**
 * A configured ERP connector of a tenant. Credentials live in the encrypted
 * "settings" column and never leave the server.
 */
class ErpConnection extends Model
{
    use BelongsToTenant, LogsActivity;

    public const DRIVERS = [
        'logo_sql' => 'Logo Tiger / Go / Enterprise (MSSQL)',
        'onec_odata' => '1C:Enterprise (OData)',
    ];

    public const ENTITIES = ['customers' => 'Müştərilər', 'items' => 'Məhsullar', 'orders' => 'Sifarişlər'];

    protected $guarded = ['id', 'cursors', 'last_sync_at', 'last_status', 'last_error'];

    protected $hidden = ['settings'];

    protected $attributes = ['interval_minutes' => 15, 'push_results' => false, 'is_active' => true];

    protected function casts(): array
    {
        return [
            'settings' => 'encrypted:array',
            'sync_entities' => 'array',
            'cursors' => 'array',
            'push_results' => 'boolean',
            'is_active' => 'boolean',
            'last_sync_at' => 'datetime',
        ];
    }

    public function setting(string $key, mixed $default = null): mixed
    {
        return data_get($this->settings, $key, $default);
    }

    public function cursor(string $entity): ?string
    {
        return $this->cursors[$entity] ?? null;
    }

    public function isDue(): bool
    {
        return $this->is_active && ($this->last_sync_at === null || $this->last_sync_at->lte(now()->subMinutes($this->interval_minutes)));
    }

    public function getActivitylogOptions(): LogOptions
    {
        // Settings (credentials) are deliberately not logged.
        return LogOptions::defaults()->logOnly(['name', 'driver', 'source', 'sync_entities', 'interval_minutes', 'push_results', 'is_active'])->logOnlyDirty();
    }
}
