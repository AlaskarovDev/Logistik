<?php

namespace Tests\Feature\Core;

use App\Filament\App\Resources\Imports\ImportJobResource;
use App\Filament\App\Resources\Roles\RoleResource;
use App\Filament\App\Resources\Users\Pages\EditUser;
use App\Filament\App\Resources\Users\UserResource;
use App\Support\Spreadsheet;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/** Regression tests for the findings of the 2026-10-22 security audit. */
class SecurityRegressionTest extends TestCase
{
    use RefreshDatabase;

    private function userManagerRole($tenant): string
    {
        $this->actAsTenant($tenant);
        $role = Role::create(['name' => 'hr', 'guard_name' => 'web', 'tenant_id' => $tenant->id]);
        $role->syncPermissions(['users.view', 'users.update', 'users.create']);

        return 'hr';
    }

    public function test_user_manager_cannot_grant_admin_or_escalate_self(): void
    {
        $tenant = $this->makeTenant();
        $hr = $this->makeUser($tenant, [$this->userManagerRole($tenant)]);
        $clerk = $this->makeUser($tenant, ['viewer']);
        $this->actingAs($hr);
        $this->actAsTenant($tenant);
        Filament::setCurrentPanel('app');

        $this->assertArrayNotHasKey('admin', UserResource::assignableRoleOptions());
        $this->assertArrayNotHasKey('dispatcher', UserResource::assignableRoleOptions(), 'dispatcher holds permissions hr lacks');

        // Tries to make a colleague admin: the admin role is dropped.
        Livewire::test(EditUser::class, ['record' => $clerk->getKey()])
            ->fillForm(['role_names' => ['admin', 'viewer']])
            ->call('save');
        $this->assertFalse($clerk->fresh()->hasRole('admin'));

        // Tries to change own roles: ignored.
        Livewire::test(EditUser::class, ['record' => $hr->getKey()])
            ->fillForm(['role_names' => ['admin']])
            ->call('save');
        $this->assertFalse($hr->fresh()->hasRole('admin'));
        $this->assertTrue($hr->fresh()->hasRole('hr'));
    }

    public function test_user_manager_cannot_touch_admin_accounts(): void
    {
        $tenant = $this->makeTenant();
        $admin = $this->makeUser($tenant);
        $hr = $this->makeUser($tenant, [$this->userManagerRole($tenant)]);
        $this->actingAs($hr);
        $this->actAsTenant($tenant);

        $this->assertFalse(UserResource::canEdit($admin));
        $this->assertFalse(UserResource::canDelete($admin));
        $this->get(UserResource::getUrl('edit', ['record' => $admin], panel: 'app'))->assertForbidden();
    }

    public function test_role_editor_cannot_add_permissions_they_lack(): void
    {
        $tenant = $this->makeTenant();
        $this->actAsTenant($tenant);
        $role = Role::create(['name' => 'role-admin', 'guard_name' => 'web', 'tenant_id' => $tenant->id]);
        $role->syncPermissions(['roles.view', 'roles.manage', 'orders.view']);
        $editor = $this->makeUser($tenant, ['role-admin']);
        $this->actingAs($editor);

        $data = [RoleResource::field('orders') => ['view', 'delete'], RoleResource::field('users') => ['view']];
        $this->assertSame(['orders.view'], RoleResource::extractPermissions($data));
    }

    public function test_import_types_follow_entity_permissions(): void
    {
        $tenant = $this->makeTenant();
        $this->actAsTenant($tenant);
        $role = Role::create(['name' => 'importer', 'guard_name' => 'web', 'tenant_id' => $tenant->id]);
        $role->syncPermissions(['imports.run', 'customers.import']);
        $this->actingAs($this->makeUser($tenant, ['importer']));

        $this->assertSame(['customers'], array_keys(ImportJobResource::allowedTypes()));
    }

    public function test_untrusted_host_header_is_rejected(): void
    {
        $this->app['env'] = 'production';
        config(['app.url' => 'https://qsl.example.com']);

        try {
            $this->withHeader('Host', 'attacker.tld')->get('https://attacker.tld/app/login')->assertStatus(400);
            $this->get('http://127.0.0.1/up')->assertOk(); // the server's own health check
        } finally {
            // Trusted hosts are static on the Request class; don't leak them into other tests.
            \Illuminate\Http\Request::setTrustedHosts([]);
            $this->app['env'] = 'testing';
        }
    }

    public function test_spreadsheet_formulas_are_neutralised(): void
    {
        $this->assertSame("'=HYPERLINK(\"x\")", Spreadsheet::safe('=HYPERLINK("x")'));
        $this->assertSame('Elçin', Spreadsheet::safe('Elçin'));
        $this->assertSame(5, Spreadsheet::safe(5));
    }
}
