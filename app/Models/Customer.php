<?php

namespace App\Models;

use App\Models\Concerns\HasExternalReference;
use App\Support\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Spatie\Activitylog\LogOptions;
use Spatie\Activitylog\Traits\LogsActivity;

class Customer extends Model
{
    use BelongsToTenant, HasExternalReference, LogsActivity, SoftDeletes;

    protected $guarded = ['id', 'portal_token', 'portal_token_hash', 'portal_last_seen_at'];

    protected $hidden = ['portal_token', 'portal_token_hash'];

    protected $attributes = ['is_active' => true, 'source' => 'manual', 'service_minutes' => 10, 'payment_terms' => 'cash', 'zone_locked' => false, 'notify_delivery' => true];

    protected function casts(): array
    {
        return [
            'lat' => 'float',
            'lng' => 'float',
            'delivery_days' => 'array',
            'credit_limit' => 'decimal:2',
            'is_active' => 'boolean',
            'zone_locked' => 'boolean',
            'notify_delivery' => 'boolean',
            'portal_token' => 'encrypted',
            'portal_last_seen_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        // Keep the delivery zone in sync with the coordinates unless a
        // dispatcher pinned it manually.
        static::saving(function (Customer $customer): void {
            if (! $customer->zone_locked && ($customer->isDirty(['lat', 'lng']) || ! $customer->exists)) {
                $customer->zone_id = Zone::locate($customer->lat, $customer->lng)?->id;
            }
        });
    }

    public function zone(): BelongsTo
    {
        return $this->belongsTo(Zone::class);
    }

    public function region(): BelongsTo
    {
        return $this->belongsTo(Region::class);
    }

    public function orders(): HasMany
    {
        return $this->hasMany(Order::class);
    }

    public function hasLocation(): bool
    {
        return $this->lat !== null && $this->lng !== null;
    }

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()->logAll()->logOnlyDirty()->logExcept(['updated_at', 'portal_token', 'portal_token_hash', 'portal_last_seen_at'])->dontSubmitEmptyLogs();
    }
}
