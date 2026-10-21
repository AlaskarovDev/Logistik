<?php

namespace Database\Seeders;

use App\Models\Tenant;
use App\Models\User;
use App\Services\TenantProvisioner;
use App\Support\Modules;
use Illuminate\Database\Seeder;
use Illuminate\Support\Str;

/**
 * Bootstraps a fresh install: one platform admin and (optionally) a demo
 * company. Passwords come from the environment, or are generated and
 * printed once. Safe to run repeatedly.
 */
class DatabaseSeeder extends Seeder
{
    public function run(TenantProvisioner $provisioner): void
    {
        $provisioner->syncPermissions();

        $platformEmail = config('qsl.seed.platform_email');
        if (! User::query()->where('email', $platformEmail)->exists()) {
            $password = config('qsl.seed.platform_password') ?: $this->generatePassword();
            $admin = new User(['name' => 'Platform Admin', 'email' => $platformEmail, 'password' => $password]);
            $admin->is_platform_admin = true;
            $admin->password_changed_at = now();
            $admin->save();
            $this->command?->warn("Platform admin: {$platformEmail} / {$password}");
        }

        if (! config('qsl.seed.demo_tenant')) {
            return;
        }

        $demoEmail = config('qsl.seed.demo_email');
        if (! Tenant::query()->where('slug', 'demo')->exists()) {
            $password = config('qsl.seed.demo_password') ?: $this->generatePassword();
            $provisioner->create([
                'name' => 'Demo Distribution MMC',
                'slug' => 'demo',
                'modules' => Modules::sellable(),
            ], ['name' => 'Demo Admin', 'email' => $demoEmail, 'password' => $password]);
            $this->command?->warn("Demo company admin: {$demoEmail} / {$password}");
        }
    }

    private function generatePassword(): string
    {
        return Str::password(14, symbols: false).'a1A';
    }
}
