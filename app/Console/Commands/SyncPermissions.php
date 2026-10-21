<?php

namespace App\Console\Commands;

use App\Models\Tenant;
use App\Services\TenantProvisioner;
use Illuminate\Console\Command;

class SyncPermissions extends Command
{
    protected $signature = 'permissions:sync';

    protected $description = 'Sync the permission catalog and refresh template roles for every tenant';

    public function handle(TenantProvisioner $provisioner): int
    {
        $count = $provisioner->syncPermissions();
        Tenant::query()->each(fn (Tenant $tenant) => $provisioner->seedRoles($tenant));

        $this->info("{$count} permissions synced for ".Tenant::count().' tenant(s).');

        return self::SUCCESS;
    }
}
