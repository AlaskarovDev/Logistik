<?php

namespace App\Filament\App\Resources\Roles\Pages;

use App\Filament\App\Resources\Roles\RoleResource;
use Filament\Resources\Pages\EditRecord;
use Illuminate\Database\Eloquent\Model;

class EditRole extends EditRecord
{
    protected static string $resource = RoleResource::class;

    protected function mutateFormDataBeforeFill(array $data): array
    {
        foreach ($this->record->permissions->pluck('name') as $name) {
            [$resource, $action] = explode('.', $name, 2);
            $data[RoleResource::field($resource)][] = $action;
        }

        return $data;
    }

    protected function handleRecordUpdate(Model $record, array $data): Model
    {
        if (RoleResource::isSystemRole($record)) {
            return $record; // admin always holds every permission
        }

        $permissions = RoleResource::extractPermissions($data);

        // Keep grants the editor cannot see or cannot give (unlicensed modules,
        // permissions a non-admin editor does not hold themselves).
        $own = auth()->user()?->hasRole('admin') ? null : auth()->user()?->getAllPermissions()->pluck('name')->all();
        $hidden = $record->permissions->pluck('name')
            ->reject(fn ($name) => array_key_exists(strstr($name, '.', true), RoleResource::visibleCatalog())
                && ($own === null || in_array($name, $own, true)));

        $record->update(['name' => $data['name']]);
        $record->syncPermissions([...$permissions, ...$hidden->all()]);

        activity('security')->performedOn($record)->event('role_updated')
            ->withProperties(['permissions' => $permissions])->log('role_updated');

        return $record;
    }
}
