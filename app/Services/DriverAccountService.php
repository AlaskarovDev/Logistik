<?php

namespace App\Services;

use App\Models\Driver;
use App\Models\User;
use App\Support\Tenancy\CurrentTenant;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use OverflowException;

/**
 * Drivers and their mobile-app login accounts, enforcing the tenant's
 * licence limits (max_drivers, max_users). A breached limit throws
 * OverflowException with a user-facing message.
 */
class DriverAccountService
{
    public function __construct(private CurrentTenant $current, private TenantProvisioner $provisioner)
    {
    }

    /** @param  array<string, mixed>  $data  form data, may contain account_email / account_password */
    public function createWithAccount(array $data): Driver
    {
        $email = Arr::pull($data, 'account_email');
        $password = Arr::pull($data, 'account_password');

        if ($data['is_active'] ?? true) {
            $this->assertDriverLimit();
        }

        return DB::transaction(function () use ($data, $email, $password) {
            $driver = Driver::query()->create($data);

            if (filled($email) && filled($password)) {
                $this->attachAccount($driver, $email, $password);
            }

            return $driver;
        });
    }

    public function attachAccount(Driver $driver, string $email, string $password): User
    {
        if ($driver->user_id !== null) {
            throw ValidationException::withMessages(['account_email' => __('Sürücünün artıq mobil hesabı var.')]);
        }
        if (User::query()->where('email', $email)->exists()) {
            throw ValidationException::withMessages(['account_email' => __('Bu e-poçt artıq istifadə olunur.')]);
        }
        $this->assertUserLimit();

        $tenant = $this->current->getOrFail();

        return DB::transaction(function () use ($driver, $email, $password, $tenant) {
            $user = $this->provisioner->createUser($tenant, [
                'name' => $driver->name,
                'email' => $email,
                'phone' => $driver->phone,
                'password' => $password,
            ], ['driver']);

            $driver->forceFill(['user_id' => $user->id])->save();

            return $user;
        });
    }

    public function resetPassword(Driver $driver, string $password): void
    {
        $user = $driver->user ?? throw ValidationException::withMessages(['password' => __('Sürücünün mobil hesabı yoxdur.')]);

        $user->forceFill(['password' => $password, 'password_changed_at' => now()])->save();
        $user->tokens()->delete();
        activity('security')->performedOn($user)->event('password_reset')->log('driver_password_reset');
    }

    /** Called when a driver is deleted: their login must stop working. */
    public function deactivateAccount(Driver $driver): void
    {
        $user = $driver->user;
        if ($user === null) {
            return;
        }

        $user->forceFill(['is_active' => false])->save();
        $user->tokens()->delete();
        DB::table('sessions')->where('user_id', $user->id)->delete();
    }

    public function assertDriverLimit(): void
    {
        $max = $this->current->getOrFail()->max_drivers;
        if ($max !== null && Driver::query()->where('is_active', true)->count() >= $max) {
            throw new OverflowException(__('Lisenziyanız :n aktiv sürücüyə icazə verir.', ['n' => $max]));
        }
    }

    public function assertUserLimit(): void
    {
        $tenant = $this->current->getOrFail();
        if ($tenant->max_users !== null && User::query()->ofTenant($tenant->id)->count() >= $tenant->max_users) {
            throw new OverflowException(__('Lisenziyanız :n istifadəçiyə icazə verir.', ['n' => $tenant->max_users]));
        }
    }
}
