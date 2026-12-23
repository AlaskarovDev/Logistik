<?php

namespace App\Console\Commands;

use App\Jobs\SyncTrackerConnection;
use App\Models\Tenant;
use App\Models\TrackerConnection;
use App\Support\Modules;
use App\Support\Tenancy\TenantScope;
use Illuminate\Console\Command;

class PollTrackers extends Command
{
    protected $signature = 'gps:poll';

    protected $description = 'Queue a position sync for every GPS platform connection whose interval has elapsed';

    public function handle(): int
    {
        $queued = 0;
        $tenants = Tenant::query()->where('is_active', true)->get()->keyBy('id');
        TrackerConnection::query()->withoutGlobalScope(TenantScope::class)->where('is_active', true)->orderBy('id')->get()
            ->each(function (TrackerConnection $connection) use ($tenants, &$queued) {
                $tenant = $tenants->get($connection->tenant_id);
                if ($tenant?->hasModule(Modules::INTEGRATIONS) && $connection->isDue()) {
                    SyncTrackerConnection::dispatch($connection->id, $tenant->id);
                    $queued++;
                }
            });
        $this->info("{$queued} tracker sync(s) queued.");

        return self::SUCCESS;
    }
}
