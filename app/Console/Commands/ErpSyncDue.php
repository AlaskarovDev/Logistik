<?php

namespace App\Console\Commands;

use App\Jobs\SyncErpConnection;
use App\Models\ErpConnection;
use App\Models\Tenant;
use App\Support\Modules;
use App\Support\Tenancy\TenantScope;
use Illuminate\Console\Command;

class ErpSyncDue extends Command
{
    protected $signature = 'erp:sync-due';

    protected $description = 'Queue a sync for every active ERP connection whose interval has elapsed';

    public function handle(): int
    {
        $queued = 0;
        $tenants = Tenant::query()->where('is_active', true)->get()->keyBy('id');

        ErpConnection::query()->withoutGlobalScope(TenantScope::class)->where('is_active', true)->orderBy('id')->get()
            ->each(function (ErpConnection $connection) use ($tenants, &$queued) {
                $tenant = $tenants->get($connection->tenant_id);
                if ($tenant?->hasModule(Modules::INTEGRATIONS) && $connection->isDue()) {
                    SyncErpConnection::dispatch($connection->id, $tenant->id);
                    $queued++;
                }
            });

        $this->info("{$queued} sync job(s) queued.");

        return self::SUCCESS;
    }
}
