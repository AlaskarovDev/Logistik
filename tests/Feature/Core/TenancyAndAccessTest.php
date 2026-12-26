<?php

namespace Tests\Feature\Core;

use App\Filament\App\Resources\Users\UserResource;
use App\Models\Activity;
use App\Support\Modules;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Gate;
use Tests\TestCase;

class TenancyAndAccessTest extends TestCase
{
    use RefreshDatabase;

    public function test_tenant_scoped_query_is_empty_without_an_active_tenant(): void
    {
        $tenant = $this->makeTenant();
        $this->actAsTenant($tenant);
        activity()->log('something');
        $this->assertSame(1, Activity::query()->where('description', 'something')->count());

        $this->actAsTenant(null);
        $this->assertSame(0, Activity::query()->count(), 'Fail-closed: no tenant => no rows');
    }

    public function test_tenants_cannot_see_each_others_audit_records(): void
    {
        $a = $this->makeTenant();
        $b = $this->makeTenant();

        $this->actAsTenant($a);
        activity()->log('a-only');
        $this->actAsTenant($b);
        activity()->log('b-only');

        $this->assertSame(['b-only'], Activity::query()->whereIn('description', ['a-only', 'b-only'])->pluck('description')->all());
    }

    public function test_each_tenant_gets_its_own_template_roles(): void
    {
        $a = $this->makeTenant();
        $b = $this->makeTenant();

        $this->assertDatabaseHas('roles', ['name' => 'admin', 'tenant_id' => $a->id]);
        $this->assertDatabaseHas('roles', ['name' => 'driver', 'tenant_id' => $b->id]);
    }

    public function test_user_from_another_tenant_cannot_be_opened(): void
    {
        $a = $this->makeTenant();
        $b = $this->makeTenant();
        $adminA = $this->makeUser($a);
        $userB = $this->makeUser($b);

        $this->actingAs($adminA)
            ->get(UserResource::getUrl('edit', ['record' => $userB], panel: 'app'))
            ->assertNotFound();

        $this->actingAs($adminA)
            ->get(UserResource::getUrl('index', panel: 'app'))
            ->assertOk()
            ->assertDontSee($userB->email);
    }

    public function test_role_without_permission_is_forbidden(): void
    {
        $tenant = $this->makeTenant();
        $driver = $this->makeUser($tenant, ['driver']);

        $this->actingAs($driver)
            ->get(UserResource::getUrl('index', panel: 'app'))
            ->assertForbidden();
    }

    public function test_permissions_of_unlicensed_modules_are_denied_even_for_admin(): void
    {
        $tenant = $this->makeTenant([Modules::RMS]);
        $admin = $this->makeUser($tenant);
        $this->actingAs($admin);
        $this->actAsTenant($tenant);

        $this->assertTrue(Gate::allows('orders.view'));
        $this->assertFalse(Gate::allows('stock.view'), 'WMS is not licensed');
    }

    public function test_expired_licence_blocks_panel_access(): void
    {
        $tenant = $this->makeTenant(attributes: ['license_expires_at' => now()->subDay()]);
        $admin = $this->makeUser($tenant);

        $this->actingAs($admin)->get('/app')->assertForbidden();
    }

    public function test_inactive_user_cannot_access_panel(): void
    {
        $tenant = $this->makeTenant();
        $user = $this->makeUser($tenant, attributes: ['is_active' => false]);

        $this->actingAs($user)->get('/app')->assertForbidden();
    }

    public function test_tenant_user_cannot_open_platform_panel_and_admin_can(): void
    {
        $tenant = $this->makeTenant();
        $this->actingAs($this->makeUser($tenant))->get('/platform')->assertForbidden();
        $admin = $this->makePlatformAdmin();
        $admin->saveAppAuthenticationSecret('JBSWY3DPEHPK3PXP'); // 2FA is mandatory for platform admins
        $this->actingAs($admin)->get('/platform/tenants')->assertOk();
    }

    public function test_tenant_id_cannot_be_reassigned(): void
    {
        $a = $this->makeTenant();
        $b = $this->makeTenant();
        $this->actAsTenant($a);

        \Illuminate\Support\Facades\Schema::create('tenant_probes', function ($t) {
            $t->id();
            $t->unsignedBigInteger('tenant_id');
            $t->timestamps();
        });
        $model = new class extends \Illuminate\Database\Eloquent\Model
        {
            use \App\Support\Tenancy\BelongsToTenant;

            protected $table = 'tenant_probes';
        };
        $model->save();
        $this->assertSame($a->id, $model->tenant_id, 'Stamped with the active tenant');

        $this->expectException(\LogicException::class);
        $model->tenant_id = $b->id;
        $model->save();
    }

    public function test_security_headers_are_sent(): void
    {
        $this->get('/app/login')
            ->assertOk()
            ->assertHeader('X-Frame-Options', 'SAMEORIGIN')
            ->assertHeader('X-Content-Type-Options', 'nosniff');
    }
}
