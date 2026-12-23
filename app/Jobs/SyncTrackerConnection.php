<?php

namespace App\Jobs;

use App\Integrations\Telematics\TrackerSyncService;
use App\Models\Tenant;
use App\Models\TrackerConnection;
use App\Support\Tenancy\CurrentTenant;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

class SyncTrackerConnection implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $timeout = 120;

    public int $tries = 1;

    public int $uniqueFor = 180;

    public function __construct(public int $connectionId, public int $tenantId)
    {
    }

    public function uniqueId(): string
    {
        return "tracker-sync-{$this->connectionId}";
    }

    public function handle(CurrentTenant $current, TrackerSyncService $sync): void
    {
        $tenant = Tenant::find($this->tenantId);
        if ($tenant === null || ! $tenant->isLicenseValid()) {
            return;
        }

        $current->runAs($tenant, function () use ($sync) {
            $connection = TrackerConnection::query()->find($this->connectionId);
            if (! $connection?->is_active) {
                return;
            }
            try {
                $sync->sync($connection);
            } catch (Throwable) {
                // Kept on the connection and shown in the panel; the next minute tries again.
            }
        });
    }
}
