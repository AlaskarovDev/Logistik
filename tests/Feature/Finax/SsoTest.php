<?php

namespace Tests\Feature\Finax;

use App\Models\Activity;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;

class SsoTest extends FinaxTestCase
{
    private Tenant $tenant;

    private array $link;

    protected function setUp(): void
    {
        parent::setUp();
        $this->tenant = $this->makeTenant();
        $this->link = $this->link($this->tenant);
    }

    private function claims(array $override = []): array
    {
        return $override + [
            'v' => 1, 'aud' => 'logistic', 'cid' => $this->link['cid'], 'sub' => 5, 'email' => 'aysel@example.test', 'name' => 'Aysel Nümunə',
            'role' => 'dispatcher', 'admin' => false, 'locale' => 'az', 'mfa' => false, 'to' => '/app/orders?tab=today',
            'iat' => now()->getTimestamp(), 'exp' => now()->getTimestamp() + 60, 'nonce' => bin2hex(random_bytes(16)),
        ];
    }

    private function sign(array $claims, ?string $secret = null): string
    {
        $part = rtrim(strtr(base64_encode(json_encode($claims)), '+/', '-_'), '=');

        return $part.'.'.hash_hmac('sha256', $part, $secret ?? $this->link['sso_secret']);
    }

    private function open(string $token): TestResponse
    {
        // Every request comes from a fresh browser unless a test signs in first.
        return $this->get('/sso/finax?token='.$token);
    }

    private function sso(array $override = []): TestResponse
    {
        return $this->open($this->sign($this->claims($override)));
    }

    private function assertRefused(TestResponse $response, string $reason): void
    {
        $response->assertForbidden()->assertSee('Finax ilə giriş alınmadı')
            ->assertHeader('Referrer-Policy', 'no-referrer')->assertHeader('Cache-Control', 'no-store, private');
        $this->assertGuest();
        $this->actAsTenant($this->tenant);
        $this->assertSame($reason, Activity::query()->where('event', 'sso_failed')->latest('id')->first()?->properties['reason']);
    }

    public function test_first_sign_in_creates_the_account(): void
    {
        $this->sso()->assertRedirect('/app/orders?tab=today')
            ->assertHeader('Referrer-Policy', 'no-referrer')->assertHeader('Cache-Control', 'no-store, private');

        $user = User::query()->where('email', 'aysel@example.test')->sole();
        $this->assertAuthenticatedAs($user);
        $this->assertSame($this->tenant->id, $user->tenant_id);
        $this->assertSame(5, $user->finax_user_id);
        $this->assertTrue($user->finax_managed);
        $this->actAsTenant($this->tenant);
        $this->assertSame(['dispatcher'], $user->roles->pluck('name')->all());
        $this->assertSame(1, Activity::query()->where('event', 'sso_login')->where('causer_id', $user->id)->count());
    }

    public function test_token_is_never_stored(): void
    {
        $token = $this->sign($this->claims());
        $this->open($token)->assertRedirect();
        $this->open($token)->assertForbidden();
        $this->assertStringNotContainsString(substr($token, -64), json_encode(DB::table('activity_log')->get()));
    }

    public function test_token_works_once(): void
    {
        $token = $this->sign($this->claims());
        $this->open($token)->assertRedirect();
        auth()->logout();
        $this->assertRefused($this->open($token), 'replayed');
    }

    public function test_forged_tokens_are_refused(): void
    {
        $other = $this->link($this->makeTenant(), ['finax_url' => 'https://b.example.test', 'hook_url' => 'https://b.example.test/hook']);
        $good = $this->sign($this->claims());
        [$part, $signature] = explode('.', $good);
        $changed = rtrim(strtr(base64_encode(json_encode($this->claims(['admin' => true, 'role' => 'admin']))), '+/', '-_'), '=');

        foreach ([
            'secret of another tenant' => $this->sign($this->claims(), $other['sso_secret']),
            'changed payload' => $changed.'.'.$signature,
            'changed signature' => $part.'.'.strrev($signature),
            'no signature' => $part,
            'empty signature' => $part.'.',
            'unknown cid' => $this->sign($this->claims(['cid' => 'fx_unknown'])),
            'array cid' => $this->sign($this->claims(['cid' => ['x']])),
            'garbage' => 'abc.def',
            'nothing' => '',
        ] as $case => $token) {
            $response = $this->open($token);
            $this->assertSame(403, $response->getStatusCode(), $case);
            $response->assertDontSee(self::FINAX);
            $this->assertGuest();
        }
        $this->get('/sso/finax?token[]=x')->assertForbidden();
        $this->assertSame(0, DB::table('activity_log')->where('event', 'sso_failed')->count(), 'unsigned requests do not fill the journal');
    }

    public function test_time_window(): void
    {
        $now = now()->getTimestamp();
        $this->assertRefused($this->sso(['iat' => $now - 100, 'exp' => $now - 40]), 'expired');
        $this->assertRefused($this->sso(['iat' => $now + 40, 'exp' => $now + 100]), 'expired');
        $this->assertRefused($this->sso(['exp' => $now + 3600]), 'invalid_token');
        $this->assertRefused($this->sso(['exp' => (string) ($now + 60)]), 'invalid_token');
        $this->sso(['iat' => $now - 80, 'exp' => $now - 20])->assertRedirect('/app/orders?tab=today'); // clocks differ a little
    }

    #[DataProvider('badClaims')]
    public function test_bad_claims_are_refused(array $claims): void
    {
        $this->assertRefused($this->sso($claims), 'invalid_token');
    }

    public static function badClaims(): array
    {
        return [
            'version' => [['v' => 2]], 'audience' => [['aud' => 'finax']], 'short nonce' => [['nonce' => 'abc']], 'no nonce' => [['nonce' => null]],
            'sub zero' => [['sub' => 0]], 'sub text' => [['sub' => 'x']], 'email' => [['email' => 'not-an-email']],
        ];
    }

    #[DataProvider('badTargets')]
    public function test_open_redirects_are_refused(string $to): void
    {
        $this->assertRefused($this->sso(['to' => $to]), 'bad_target');
    }

    public static function badTargets(): array
    {
        return array_map(fn ($to) => [$to], [
            'https://evil.test', '//evil.test', '/app//evil.test', '/\\evil.test', '/app\\evil', '/apple', '/platform', 'app',
            'javascript:alert(1)', '/app/../platform', '/app/%2e%2e/platform', "/app\n", "/app/x\r\nX: y", '/app@evil.test',
        ]);
    }

    public function test_default_target_is_the_panel(): void
    {
        $this->sso(['to' => ''])->assertRedirect('/app');
    }

    public function test_role_escalation_is_refused(): void
    {
        $this->assertRefused($this->sso(['role' => 'admin', 'admin' => false]), 'role_denied');
        $this->assertRefused($this->sso(['role' => 'admin', 'admin' => 'true']), 'role_denied');
        $this->assertRefused($this->sso(['role' => 'superuser', 'admin' => true]), 'role_unknown');
        $this->assertRefused($this->sso(['role' => null]), 'role_unknown');
        $this->assertDatabaseMissing('users', ['email' => 'aysel@example.test']);

        $this->sso(['role' => 'admin', 'admin' => true])->assertRedirect();
        $this->assertTrue(auth()->user()->hasRole('admin'));
    }

    public function test_managed_role_follows_finax_but_manual_role_does_not(): void
    {
        $this->sso(['role' => 'admin', 'admin' => true])->assertRedirect();
        $this->sso(['role' => 'viewer', 'name' => 'Aysel Yeni', 'email' => 'yeni@example.test'])->assertRedirect();
        $user = User::query()->where('finax_user_id', 5)->sole();
        $this->actAsTenant($this->tenant);
        $this->assertSame(['viewer'], $user->roles->pluck('name')->all());
        $this->assertSame(['Aysel Yeni', 'yeni@example.test'], [$user->name, $user->email]);

        $manual = $this->makeUser($this->tenant, ['dispatcher'], ['email' => 'Manual@example.test', 'name' => 'Əl ilə']);
        $this->sso(['sub' => 6, 'email' => 'manual@example.test', 'role' => 'viewer'])->assertRedirect();
        $this->assertAuthenticatedAs($manual);
        $manual = $manual->fresh();
        $this->actAsTenant($this->tenant);
        $this->assertSame(['dispatcher'], $manual->roles->pluck('name')->all());
        $this->assertSame(['Əl ilə', 6, false], [$manual->name, $manual->finax_user_id, $manual->finax_managed]);
    }

    public function test_manual_admin_needs_a_finax_admin_every_time(): void
    {
        $admin = $this->makeUser($this->tenant, ['admin'], ['email' => 'boss@example.test']);
        $this->assertRefused($this->sso(['email' => 'boss@example.test']), 'admin_required');
        $this->sso(['email' => 'boss@example.test', 'admin' => true])->assertRedirect();
        $this->assertAuthenticatedAs($admin);
        auth()->logout();
        $this->assertRefused($this->sso(['email' => 'boss@example.test']), 'admin_required');
    }

    public function test_linked_manual_account_is_not_taken_over_by_email(): void
    {
        $user = $this->makeUser($this->tenant, ['dispatcher'], ['email' => 'manual@example.test']);
        $this->sso(['email' => 'manual@example.test'])->assertRedirect();
        auth()->logout();
        $this->assertRefused($this->sso(['sub' => 99, 'email' => 'manual@example.test']), 'already_linked');
        $this->assertSame(5, $user->fresh()->finax_user_id);
    }

    public function test_accounts_of_others_are_refused(): void
    {
        $foreign = $this->makeUser($this->makeTenant());
        $root = $this->makePlatformAdmin();
        $this->assertRefused($this->sso(['email' => $foreign->email, 'admin' => true]), 'email_taken');
        $this->assertRefused($this->sso(['email' => strtoupper($foreign->email), 'admin' => true]), 'email_taken');
        $this->assertRefused($this->sso(['email' => $root->email, 'admin' => true]), 'email_taken');

        // The same Finax user id in another tenant is another person.
        $foreign->forceFill(['finax_user_id' => 5, 'finax_managed' => true])->save();
        $this->sso()->assertRedirect();
        $this->assertSame($this->tenant->id, auth()->user()->tenant_id);
    }

    public function test_inactive_and_deleted_accounts_are_refused(): void
    {
        $this->makeUser($this->tenant, ['viewer'], ['email' => 'off@example.test', 'is_active' => false]);
        $this->assertRefused($this->sso(['email' => 'off@example.test']), 'inactive');
        $this->makeUser($this->tenant, ['viewer'], ['email' => 'gone@example.test'])->delete();
        $this->assertRefused($this->sso(['email' => 'gone@example.test']), 'account_deleted');
    }

    public function test_licence_and_user_limit(): void
    {
        $this->tenant->update(['max_users' => 0]);
        $this->assertRefused($this->sso(), 'user_limit');
        $this->tenant->update(['max_users' => null, 'license_expires_at' => now()->subDays(2)]);
        $this->assertRefused($this->sso(), 'not_licensed');
        $this->tenant->update(['license_expires_at' => null, 'is_active' => false]);
        $this->assertRefused($this->sso(), 'not_licensed');
    }

    public function test_unlinked_firm_cannot_sign_in(): void
    {
        $this->withToken($this->link['api_key'])->deleteJson('/api/finax/link')->assertOk();
        $this->sso()->assertForbidden();
        $this->assertGuest();
    }

    public function test_two_factor_rules(): void
    {
        $user = $this->makeUser($this->tenant, ['dispatcher'], ['email' => 'mfa@example.test']);
        $user->saveAppAuthenticationSecret('SECRETSECRET');
        $this->sso(['email' => 'mfa@example.test'])->assertRedirect('/app/login')->assertSessionHas('filament.notifications');
        $this->assertGuest();
        $this->assertNull($user->fresh()->finax_user_id);
        $this->sso(['email' => 'mfa@example.test', 'mfa' => true])->assertRedirect('/app/orders?tab=today');
        $this->assertAuthenticatedAs($user);
        auth()->logout();

        $this->tenant->update(['settings' => ['security' => ['require_mfa' => true]]]);
        $this->sso(['sub' => 8])->assertRedirect('/app/login');
        $this->assertGuest();
        $this->assertDatabaseMissing('users', ['email' => 'aysel@example.test']);
        $this->sso(['sub' => 8, 'mfa' => true])->assertRedirect('/app/orders?tab=today');
    }

    public function test_two_factor_refusal_ends_the_session_of_another_person(): void
    {
        $this->tenant->update(['settings' => ['security' => ['require_mfa' => true]]]);
        $this->actingAs($this->makeUser($this->tenant));
        $this->sso()->assertRedirect('/app/login');
        $this->assertGuest();
    }

    public function test_session_is_replaced(): void
    {
        $this->actingAs($this->makeUser($this->tenant));
        $this->withSession(['left_over' => 'x', 'password_hash_web' => 'old']);
        $before = session()->getId();
        $this->sso()->assertRedirect()->assertSessionMissing('left_over');
        $this->assertNotSame($before, session()->getId());
        $this->assertSame('aysel@example.test', auth()->user()->email);
    }

    public function test_brand_and_way_back_are_shown_only_after_sso(): void
    {
        $this->sso()->assertRedirect();
        $this->get('/app/finax')->assertForbidden(); // a dispatcher
        $this->sso(['sub' => 6, 'email' => 'admin@example.test', 'role' => 'admin', 'admin' => true])->assertRedirect();
        $this->get('/app/finax')->assertOk()->assertSee('Finax Logistic')->assertSee('Finax-a qayıt')->assertSee('href="'.self::FINAX.'"', false);

        $this->post('/app/logout')->assertRedirect('/app/login'); // stays here, Finax is not touched
        $this->assertGuest();
        $this->get('/app/login')->assertOk()->assertDontSee('Finax Logistic');

        auth()->forgetGuards();
        $this->actingAs($this->makeUser($this->tenant));
        $this->get('/app/finax')->assertOk()->assertDontSee('Finax Logistic')->assertDontSee('Finax-a qayıt')->assertSee(config('app.name'));
    }
}
