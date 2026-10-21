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
        abort_unless(UserResource::canManageUser($record), 403);

        $requested = Arr::pull($data, 'role_names', []);
        $current = $record->roles->pluck('name')->all();

        if ($record->is(auth()->user())) {
            // Nobody changes their own roles or locks themselves out.
            $roles = $current;
            $data['is_active'] = true;
        } else {
            // Roles the editor cannot grant stay exactly as they were.
            $grantable = array_keys(UserResource::assignableRoleOptions());
            $kept = array_diff($current, $grantable);
            $roles = array_values(array_unique([...$kept, ...UserResource::grantableRoles((array) $requested)]));
        }

        $passwordChanged = filled($data['password'] ?? null);
        if ($passwordChanged) {
            $record->password_changed_at = now();
        }
        $deactivated = $record->is_active && array_key_exists('is_active', $data) && ! $data['is_active'];

        $record->fill($data)->save();
        if ($roles !== $current) {
            $record->syncRoles($roles);
            activity('security')->performedOn($record)->event('roles_changed')
                ->withProperties(['from' => $current, 'to' => $roles])->log('roles_changed');
        }

        if (($passwordChanged || $deactivated) && ! $record->is(auth()->user())) {
            UserResource::revokeAccess($record);
        }

        return $record;
    }
}
