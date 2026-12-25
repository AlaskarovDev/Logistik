<?php

namespace Tests\Feature\Core;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class RequiredMultiFactorTest extends TestCase
{
    use RefreshDatabase;

    private const SETUP = '/multi-factor-authentication/set-up';

    private function withSecret(User $user): User
    {
        $user->saveAppAuthenticationSecret('JBSWY3DPEHPK3PXP');

        return $user->refresh();
    }

    public function test_company_rule_sends_users_without_2fa_to_the_set_up_page(): void
    {
        $tenant = $this->makeTenant();
        $user = $this->makeUser($tenant);
        $this->actingAs($user)->get('/app')->assertOk();

        $tenant->update(['settings' => ['security' => ['require_mfa' => true]]]);
        $this->actingAs($user->fresh())->get('/app')->assertRedirectContains(self::SETUP);
        $this->get('/app/orders')->assertRedirectContains(self::SETUP);
        $this->get('/app'.self::SETUP)->assertOk();

        $this->actingAs($this->withSecret($user))->get('/app')->assertOk();
    }

    public function test_rule_of_one_company_does_not_touch_another(): void
    {
        $this->makeTenant()->update(['settings' => ['security' => ['require_mfa' => true]]]);
        $this->actingAs($this->makeUser($this->makeTenant()))->get('/app')->assertOk();
    }

    public function test_platform_admin_always_needs_2fa(): void
    {
        $admin = $this->makePlatformAdmin();
        $this->actingAs($admin)->get('/platform')->assertRedirectContains(self::SETUP);
        $this->get('/platform'.self::SETUP)->assertOk();
        $this->actingAs($this->withSecret($admin))->get('/platform')->assertOk();
    }

    public function test_second_factor_checked_in_finax_is_enough(): void
    {
        $tenant = $this->makeTenant();
        $tenant->update(['settings' => ['security' => ['require_mfa' => true]]]);
        $user = $this->makeUser($tenant);
        $this->actingAs($user)->withSession(['finax_mfa' => true])->get('/app')->assertOk();
        $this->actingAs($user)->withSession(['finax_mfa' => false])->get('/app')->assertRedirectContains(self::SETUP);
    }
}
