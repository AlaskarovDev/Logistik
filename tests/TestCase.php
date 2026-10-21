<?php

namespace Tests;

use App\Models\Tenant;
use App\Models\User;
use App\Services\TenantProvisioner;
use App\Support\Modules;
use App\Support\Tenancy\CurrentTenant;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Support\Str;

abstract class TestCase extends BaseTestCase
{
    protected function provisioner(): TenantProvisioner
    {
        return app(TenantProvisioner::class);
    }

    /** @param  list<string>|null  $modules */
    protected function makeTenant(?array $modules = null, array $attributes = []): Tenant
    {
        return $this->provisioner()->create([
            'name' => 'Tenant '.Str::random(6),
            'modules' => $modules ?? Modules::sellable(),
            ...$attributes,
        ]);
    }

    /** @param  list<string>  $roles */
    protected function makeUser(Tenant $tenant, array $roles = ['admin'], array $attributes = []): User
    {
        return $this->provisioner()->createUser($tenant, [
            'name' => 'User '.Str::random(5),
            'email' => Str::lower(Str::random(10)).'@example.test',
            'password' => 'Secret-Pass-123',
            ...$attributes,
        ], $roles);
    }

    protected function makePlatformAdmin(): User
    {
        $user = new User(['name' => 'Root', 'email' => 'root-'.Str::random(5).'@example.test', 'password' => 'Secret-Pass-123']);
        $user->is_platform_admin = true;
        $user->save();

        return $user;
    }

    /** Activate a tenant for code under test that runs outside HTTP. */
    protected function actAsTenant(?Tenant $tenant): void
    {
        app(CurrentTenant::class)->set($tenant);
    }
}
