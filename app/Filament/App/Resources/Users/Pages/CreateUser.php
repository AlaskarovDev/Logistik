<?php

namespace App\Filament\App\Resources\Users\Pages;

use App\Filament\App\Resources\Users\UserResource;
use App\Models\User;
use App\Services\TenantProvisioner;
use App\Support\Tenancy\CurrentTenant;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\CreateRecord;
use Filament\Support\Exceptions\Halt;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Arr;

class CreateUser extends CreateRecord
{
    protected static string $resource = UserResource::class;

    protected function handleRecordCreation(array $data): Model
    {
        $tenant = app(CurrentTenant::class)->getOrFail();

        if ($tenant->max_users !== null && User::query()->ofTenant($tenant->id)->count() >= $tenant->max_users) {
            Notification::make()->danger()
                ->title(__('İstifadəçi limiti dolub'))
                ->body(__('Lisenziyanız :n istifadəçiyə icazə verir.', ['n' => $tenant->max_users]))
                ->send();

            throw new Halt;
        }

        $roles = array_values(array_intersect(Arr::pull($data, 'role_names', []), array_keys(UserResource::roleOptions())));

        return app(TenantProvisioner::class)->createUser($tenant, $data, $roles);
    }
}
