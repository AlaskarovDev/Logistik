<?php

namespace App\Models;

use App\Support\Tenancy\CurrentTenant;
use App\Support\Tenancy\TenantScope;
use Spatie\Activitylog\Models\Activity as BaseActivity;

/**
 * Audit trail entry. Stamped with the active tenant and, like every other
 * tenant-owned model, invisible to other tenants.
 */
class Activity extends BaseActivity
{
    protected static function booted(): void
    {
        static::addGlobalScope(new TenantScope);

        static::creating(function (self $activity): void {
            if ($activity->tenant_id === null) {
                $activity->tenant_id = app(CurrentTenant::class)->id()
                    ?? $activity->subject?->tenant_id
                    ?? $activity->causer?->tenant_id;
            }

            $request = request();
            if ($request && ! app()->runningInConsole()) {
                $activity->properties = $activity->properties->merge([
                    'ip' => $request->ip(),
                    'user_agent' => substr((string) $request->userAgent(), 0, 255),
                ]);
            }
        });

        // The audit trail is append-only.
        static::updating(fn () => false);
        static::deleting(fn () => app()->runningInConsole());
    }
}
