<?php

namespace App\Filament\Platform\Resources\Tenants\Pages;

use App\Filament\Platform\Resources\Tenants\TenantResource;
use App\Services\TenantProvisioner;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Arr;

class CreateTenant extends CreateRecord
{
    protected static string $resource = TenantResource::class;

    protected function handleRecordCreation(array $data): Model
    {
        $admin = Arr::pull($data, 'admin');
        if (blank($data['slug'] ?? null)) {
            unset($data['slug']);
        }

        return app(TenantProvisioner::class)->create($data, $admin);
    }
}
