<?php

namespace App\Models;

use App\Support\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Spatie\Activitylog\LogOptions;
use Spatie\Activitylog\Traits\LogsActivity;

/**
 * A way to reach customers (SMS gateway, WhatsApp). Channels are tried in
 * "sort" order; the next one is used when a channel rejects a message.
 * Credentials live in the encrypted "settings" and never leave the server.
 */
class MessagingChannel extends Model
{
    use BelongsToTenant, LogsActivity;

    public const DRIVERS = [
        'http' => 'SMS (provayderin HTTP API-si)',
        'whatsapp_cloud' => 'WhatsApp Business (Meta Cloud API)',
        'test' => 'Sınaq — göndərmir, yalnız jurnala yazır',
    ];

    protected $guarded = ['id', 'last_status', 'last_error', 'last_used_at'];

    protected $hidden = ['settings'];

    protected $attributes = ['is_active' => true, 'sort' => 10];

    protected function casts(): array
    {
        return ['settings' => 'encrypted:array', 'is_active' => 'boolean', 'last_used_at' => 'datetime'];
    }

    public function setting(string $key, mixed $default = null): mixed
    {
        return data_get($this->settings, $key) ?? $default;
    }

    public function getActivitylogOptions(): LogOptions
    {
        // Settings (credentials) are deliberately not logged.
        return LogOptions::defaults()->logOnly(['name', 'driver', 'sort', 'is_active'])->logOnlyDirty()->dontSubmitEmptyLogs();
    }
}
