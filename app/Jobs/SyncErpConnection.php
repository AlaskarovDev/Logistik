<?php

namespace App\Jobs;

use App\Integrations\ErpSyncService;
use App\Models\ErpConnection;
use App\Models\Tenant;
use App\Support\Tenancy\CurrentTenant;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

class SyncErpConnection implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $timeout = 1800;

    public int $tries = 1;

    public int $uniqueFor = 1800;

    public function __construct(public int $connectionId, public int $tenantId)
    {
    }

    public function uniqueId(): string
    {
        return "erp-sync-{$this->connectionId}";
    }

    public function handle(CurrentTenant $current, ErpSyncService $sync): void
    {
        $tenant = Tenant::find($this->tenantId);
        if ($tenant === null || ! $tenant->isLicenseValid()) {
            return;
        }

        $current->runAs($tenant, function () use ($sync) {
            $connection = ErpConnection::query()->find($this->connectionId);
            if ($connection?->is_active) {
                $sync->sync($connection);
            }
        });
    }
}
