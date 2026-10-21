<?php

namespace App\Filament\App\Resources\Roles\Pages;

use App\Filament\App\Resources\Roles\RoleResource;
use App\Support\Tenancy\CurrentTenant;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Database\Eloquent\Model;
use Spatie\Permission\Models\Role;

class CreateRole extends CreateRecord
{
    protected static string $resource = RoleResource::class;

    protected function handleRecordCreation(array $data): Model
    {
        $permissions = RoleResource::extractPermissions($data);

        $role = Role::create([
            'name' => $data['name'],
            'guard_name' => 'web',
            'tenant_id' => app(CurrentTenant::class)->id(),
        ]);
        $role->syncPermissions($permissions);

        return $role;
    }
}
