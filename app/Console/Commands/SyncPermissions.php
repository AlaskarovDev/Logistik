<?php

namespace App\Console\Commands;

use App\Models\Tenant;
use App\Services\TenantProvisioner;
use Illuminate\Console\Command;

class SyncPermissions extends Command
{
    protected $signature = 'permissions:sync';

    protected $description = 'Sync the permission catalog, template roles and default reason codes for every tenant';

    public function handle(TenantProvisioner $provisioner): int
    {
        $count = $provisioner->syncPermissions();
        Tenant::query()->each(function (Tenant $tenant) use ($provisioner) {
            $provisioner->seedRoles($tenant);
            $provisioner->seedReasons($tenant);
        });

        $this->info("{$count} permissions synced for ".Tenant::count().' tenant(s).');

        return self::SUCCESS;
    }
}
