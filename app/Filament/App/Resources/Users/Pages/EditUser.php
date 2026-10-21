<?php

namespace App\Filament\App\Resources\Users\Pages;

use App\Filament\App\Resources\Users\UserResource;
use App\Models\User;
use Filament\Resources\Pages\EditRecord;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Arr;

class EditUser extends EditRecord
{
    protected static string $resource = UserResource::class;

    protected function mutateFormDataBeforeFill(array $data): array
    {
        $data['role_names'] = $this->record->roles->pluck('name')->all();

        return $data;
    }

    /** @param  User  $record */
    protected function handleRecordUpdate(Model $record, array $data): Model
    {
        $roles = array_values(array_intersect(Arr::pull($data, 'role_names', []), array_keys(UserResource::roleOptions())));

        // An administrator cannot lock themselves out.
        if ($record->is(auth()->user())) {
            $data['is_active'] = true;
            if ($record->hasRole('admin') && ! in_array('admin', $roles, true)) {
                $roles[] = 'admin';
            }
        }

        if (filled($data['password'] ?? null)) {
            $record->password_changed_at = now();
        }

        $passwordChanged = filled($data['password'] ?? null);
        $deactivated = $record->is_active && array_key_exists('is_active', $data) && ! $data['is_active'];

        $record->fill($data)->save();
        $record->syncRoles($roles);

        if (($passwordChanged || $deactivated) && ! $record->is(auth()->user())) {
            UserResource::revokeAccess($record);
        }

        return $record;
    }
}
