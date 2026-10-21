<?php

namespace App\Support\Tenancy;

use App\Models\Tenant;
use Closure;

/**
 * Holds the tenant of the current request / job. Registered as a scoped
 * singleton so it is reset between requests and queue jobs (Octane-safe).
 */
class CurrentTenant
{
    private ?Tenant $tenant = null;

    public function set(?Tenant $tenant): void
    {
        $this->tenant = $tenant;

        // Roles and permissions are scoped per tenant (spatie "teams").
        setPermissionsTeamId($tenant?->getKey());
    }

    public function get(): ?Tenant
    {
        return $this->tenant;
    }

    public function id(): ?int
    {
        return $this->tenant?->getKey();
    }

    public function check(): bool
    {
        return $this->tenant !== null;
    }

    public function getOrFail(): Tenant
    {
        return $this->tenant ?? throw new TenantNotResolved('No tenant is active for this request.');
    }

    /**
     * Run a callback as another tenant (used by queue jobs, console commands
     * and platform admins), restoring the previous tenant afterwards.
     */
    public function runAs(?Tenant $tenant, Closure $callback): mixed
    {
        $previous = $this->tenant;
        $this->set($tenant);

        try {
            return $callback($tenant);
        } finally {
            $this->set($previous);
        }
    }
}
