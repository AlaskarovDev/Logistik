<?php

namespace App\Support\Tenancy;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Scope;

/**
 * Restricts every query on a tenant-owned model to the active tenant.
 *
 * Fail-closed: when no tenant is active the query matches nothing, so a
 * missing middleware can never leak another company's rows. Code that
 * legitimately works across tenants (platform panel, console jobs) must
 * opt out explicitly with withoutGlobalScope(TenantScope::class).
 */
class TenantScope implements Scope
{
    public function apply(Builder $builder, Model $model): void
    {
        $tenantId = app(CurrentTenant::class)->id();
        $column = $model->qualifyColumn('tenant_id');

        if ($tenantId === null) {
            $builder->whereRaw('1 = 0');

            return;
        }

        $builder->where($column, $tenantId);
    }
}
