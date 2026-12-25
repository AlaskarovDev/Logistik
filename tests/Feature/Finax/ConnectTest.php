<?php

namespace Tests\Feature\Finax;

use App\Filament\App\Pages\FinaxLink;
use App\Filament\App\Resources\ApiClients\ApiClientResource;
use App\Models\ApiClient;
use App\Models\FinaxConnection;
use App\Models\User;
use App\Models\Warehouse;
use App\Models\WebhookEndpoint;
use App\Support\Modules;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;

class ConnectTest extends FinaxTestCase
{
    private function user(int $sub, array $override = []): array
    {
        return $override + ['sub' => $sub, 'email' => "user{$sub}@example.test", 'name' => "İstifadəçi {$sub}", 'role' => 'dispatcher', 'admin' => false, 'active' => true];
    }

    /** An account as SSO creates it. */
    private function managed($tenant, int $sub, array $roles = ['dispatcher']): User
    {
        $user = $this->makeUser($tenant, $roles, ['email' => "user{$sub}@example.test"]);
        $user->forceFill(['finax_user_id' => $sub, 'finax_managed' => true])->save();

        return $user;
    }

    public function test_pairing_returns_keys_and_creates_client_and_endpoint(): void
    {
        $tenant = $this->makeTenant();
        $data = $this->link($tenant);

        $this->assertSame(['cid', 'app_url', 'api_key', 'sso_secret', 'hook_secret', 'tenant', 'modules', 'roles'], array_keys($data));
        $this->assertSame($tenant->name, $data['tenant']['name']);
        $this->assertSame('Administrator', $data['roles']['admin']);
        $this->assertContains('wms', $data['modules']);

        $this->actAsTenant($tenant);
        $connection = FinaxConnection::query()->sole();
        $this->assertTrue($connection->is_active);
        $this->assertSame('finax', $connection->apiClient->default_source);
        $this->assertSame(self::FINAX.'/?page=logistic&action=hook', $connection->webhookEndpoint->url);
        $this->assertSame($data['hook_secret'], $connection->webhookEndpoint->secret);
        $this->assertTrue($connection->webhookEndpoint->subscribesTo('trip.expense'));
    }

    public function test_secrets_are_stored_encrypted_and_never_logged(): void
    {
        $tenant = $this->makeTenant();
        $code = $this->newCode($tenant);
        $data = $this->pair($code)->assertCreated()->assertHeader('Cache-Control', 'no-store, private')->json('data');

        $dump = json_encode([DB::table('finax_connections')->get(), DB::table('webhook_endpoints')->get(), DB::table('api_clients')->get(),
            DB::table('activity_log')->get(), DB::table('integration_logs')->get()]);
        foreach ([$code, str_replace('-', '', $code), $data['sso_secret'], $data['hook_secret'], $data['api_key']] as $secret) {
            $this->assertStringNotContainsString($secret, $dump);
        }
    }

    public function test_code_works_once_and_expires(): void
    {
        $tenant = $this->makeTenant();
        $code = $this->newCode($tenant);
        $this->pair($code)->assertCreated();
        $this->pair($code)->assertStatus(422)->assertJsonPath('error.code', 'invalid_code');
        $this->pair('AAAA-BBBB-CCCC')->assertStatus(422)->assertJsonPath('error.code', 'invalid_code');

        $code = $this->newCode($tenant);
        $this->travel(16)->minutes();
        $this->pair($code)->assertStatus(422)->assertJsonPath('error.code', 'invalid_code');
    }

    public function test_only_the_newest_code_works_and_case_does_not_matter(): void
    {
        $tenant = $this->makeTenant();
        $old = $this->newCode($tenant);
        $new = $this->newCode($tenant);
        $this->pair($old)->assertStatus(422);
        $this->pair(strtolower(str_replace('-', ' ', $new)))->assertCreated();
    }

    public function test_simultaneous_pairing_creates_one_link(): void
    {
        $tenant = $this->makeTenant();
        $code = $this->newCode($tenant);

        // The second request runs entirely between the first one's lookup and its claim of the code.
        $second = null;
        $done = false;
        DB::listen(function ($query) use (&$second, &$done, $code) {
            if (! $done && str_starts_with($query->sql, 'select') && str_contains($query->sql, '"code_hash" = ?')) {
                $done = true;
                $second = $this->pair($code)->getStatusCode();
            }
        });
        $this->pair($code)->assertStatus(422)->assertJsonPath('error.code', 'invalid_code');

        $this->assertSame(201, $second);
        $this->assertSame(1, ApiClient::query()->withoutGlobalScopes()->count());
        $this->assertSame(1, WebhookEndpoint::query()->withoutGlobalScopes()->count());
    }

    public function test_addresses_must_share_an_origin_and_be_public(): void
    {
        $tenant = $this->makeTenant();
        $code = $this->newCode($tenant);
        foreach ([
            ['hook_url' => 'https://evil.example.test/?page=logistic&action=hook'],
            ['hook_url' => 'http://finax.example.test/?page=logistic&action=hook'],
            ['hook_url' => 'https://finax.example.test:8443/'],
            ['hook_url' => 'https://finax.example.test@evil.example.test/'],
            ['finax_url' => 'javascript:alert(1)'],
            ['finax_url' => self::FINAX.'/?x=1'],
        ] as $override) {
            $this->pair($code, $override)->assertStatus(422);
        }

        config(['integrations.allow_private_webhooks' => false]);
        $this->pair($code, ['finax_url' => 'https://127.0.0.1', 'hook_url' => 'https://127.0.0.1/?page=logistic&action=hook'])
            ->assertStatus(422)->assertJsonPath('error.code', 'invalid_url');

        config(['integrations.allow_private_webhooks' => true]);
        $this->pair($code)->assertCreated(); // a wrong address does not use the code up
    }

    public function test_pairing_needs_a_valid_licence_with_integrations(): void
    {
        $this->pair($this->newCode($this->makeTenant([Modules::RMS])))->assertForbidden()->assertJsonPath('error.code', 'not_licensed');
        $this->pair($this->newCode($this->makeTenant(attributes: ['license_expires_at' => now()->subDay()])))->assertForbidden();
    }

    public function test_pairing_is_throttled(): void
    {
        for ($i = 0; $i < 10; $i++) {
            $this->pair('WRONG')->assertStatus(422);
        }
        $this->pair('WRONG')->assertStatus(429);
    }

    public function test_pairing_again_disables_the_old_keys(): void
    {
        $tenant = $this->makeTenant();
        $old = $this->link($tenant);
        $new = $this->link($tenant);

        $this->withToken($old['api_key'])->getJson('/api/finax/status')->assertForbidden();
        $this->withToken($new['api_key'])->getJson('/api/finax/status')->assertOk();
        $this->assertNotSame($old['cid'], $new['cid']);
        $this->actAsTenant($tenant);
        $this->assertSame(1, WebhookEndpoint::query()->where('is_active', true)->count());
        $this->assertSame(1, FinaxConnection::query()->count());
    }

    public function test_pairing_with_another_firm_forgets_user_ids(): void
    {
        $tenant = $this->makeTenant();
        $this->link($tenant);
        $user = $this->managed($tenant, 7);

        $this->link($tenant);
        $this->assertSame(7, $user->fresh()->finax_user_id, 'same firm');

        $this->link($tenant, ['finax_url' => 'https://other.example.test', 'hook_url' => 'https://other.example.test/?page=logistic&action=hook']);
        $this->assertNull($user->fresh()->finax_user_id);
    }

    public function test_status_lists_only_own_warehouses(): void
    {
        $tenant = $this->makeTenant();
        $other = $this->makeTenant();
        foreach ([[$tenant, 'MAIN'], [$other, 'FOREIGN']] as [$t, $code]) {
            $this->actAsTenant($t);
            Warehouse::query()->create(['code' => $code, 'name' => "Anbar {$code}"]);
        }
        $key = $this->link($tenant)['api_key'];

        $this->withToken($key)->getJson('/api/finax/status')->assertOk()
            ->assertJsonPath('data.tenant.name', $tenant->name)
            ->assertJsonPath('data.warehouses', [['code' => 'MAIN', 'name' => 'Anbar MAIN']]);
    }

    public function test_other_api_keys_cannot_use_the_link(): void
    {
        $tenant = $this->makeTenant();
        $this->link($tenant);
        $this->actAsTenant($tenant);
        $client = new ApiClient(['name' => 'ERP', 'scopes' => ['users:sync']]);
        $key = $client->issueKey();
        $client->save();

        $this->withToken($key)->getJson('/api/finax/status')->assertForbidden()->assertJsonPath('error.code', 'not_linked');
        $this->withToken($key)->postJson('/api/finax/users', ['users' => [$this->user(1)]])->assertForbidden();
        $this->withToken($key)->deleteJson('/api/finax/link')->assertForbidden();
        $this->assertTrue($this->connectionOf($tenant)->is_active);
    }

    public function test_unlink_stops_keys_and_signs_managed_accounts_out(): void
    {
        $tenant = $this->makeTenant();
        $key = $this->link($tenant)['api_key'];
        $managed = $this->managed($tenant, 1);
        $manual = $this->makeUser($tenant);
        $managed->createToken('phone', ['mobile']);
        $manual->createToken('phone', ['mobile']);

        $this->withToken($key)->deleteJson('/api/finax/link')->assertOk()->assertJsonPath('data.linked', false);
        $this->withToken($key)->getJson('/api/finax/status')->assertForbidden();

        $connection = $this->connectionOf($tenant);
        $this->assertFalse($connection->is_active);
        $this->assertNull($connection->sso_secret);
        $this->assertSame(0, $managed->tokens()->count());
        $this->assertTrue($managed->fresh()->is_active);
        $this->assertSame(1, $manual->tokens()->count());
        $this->assertSame(0, WebhookEndpoint::query()->withoutGlobalScopes()->where('is_active', true)->count());
    }

    public function test_user_sync_switches_missing_accounts_off_and_back_on(): void
    {
        $tenant = $this->makeTenant();
        $key = $this->link($tenant)['api_key'];
        [$stays, $missing, $inactive] = [$this->managed($tenant, 1), $this->managed($tenant, 2), $this->managed($tenant, 3)];
        $missing->createToken('phone', ['mobile']);
        DB::table('sessions')->insert(['id' => 's1', 'user_id' => $missing->id, 'payload' => '', 'last_activity' => time()]);
        $manual = $this->makeUser($tenant);
        $foreign = $this->managed($this->makeTenant(), 9);

        $list = [$this->user(1, ['role' => 'viewer', 'name' => 'Yeni Ad']), $this->user(3, ['active' => false]), $this->user(4)];
        $this->withToken($key)->postJson('/api/finax/users', ['users' => $list])->assertOk()
            ->assertExactJson(['data' => ['updated' => 1, 'disabled' => 2, 'pending' => 1, 'errors' => []]]);

        $this->actAsTenant($tenant);
        $this->assertSame('Yeni Ad', $stays->fresh()->name);
        $this->assertSame(['viewer'], $stays->fresh()->roles->pluck('name')->all());
        $this->assertFalse($missing->fresh()->is_active);
        $this->assertFalse($inactive->fresh()->is_active);
        $this->assertSame(0, $missing->tokens()->count());
        $this->assertSame(0, DB::table('sessions')->count());
        $this->assertTrue($manual->fresh()->is_active);
        $this->assertTrue($foreign->fresh()->is_active);

        // Back in Finax: on again. Switched off by an admin here: stays off.
        $stays->fresh()->update(['is_active' => false]);
        $this->withToken($key)->postJson('/api/finax/users', ['users' => [$this->user(1), $this->user(2)]])->assertOk();
        $this->assertTrue($missing->fresh()->is_active);
        $this->assertFalse($stays->fresh()->is_active);
    }

    public function test_user_sync_cannot_escalate_or_take_accounts(): void
    {
        $tenant = $this->makeTenant();
        $key = $this->link($tenant)['api_key'];
        $managed = $this->managed($tenant, 1, ['admin']);
        $managed->createToken('phone', ['mobile']);
        $manualAdmin = $this->makeUser($tenant);
        $foreign = $this->makeUser($this->makeTenant());

        $response = $this->withToken($key)->postJson('/api/finax/users', ['users' => [
            $this->user(1, ['role' => 'admin', 'admin' => false]),
            $this->user(2, ['email' => $manualAdmin->email]),
            $this->user(3, ['email' => strtoupper($foreign->email), 'admin' => true, 'role' => 'admin']),
        ]])->assertOk();

        $this->assertSame(['role_denied', 'admin_required', 'email_taken'], array_column($response->json('data.errors'), 'code'));
        $this->assertSame(0, $managed->tokens()->count(), 'signed out');
        $this->assertNull($manualAdmin->fresh()->finax_user_id);
        $this->assertNull($foreign->fresh()->finax_user_id);
    }

    public function test_user_sync_refuses_an_empty_list(): void
    {
        $tenant = $this->makeTenant();
        $key = $this->link($tenant)['api_key'];
        $user = $this->managed($tenant, 1);
        $this->withToken($key)->postJson('/api/finax/users', ['users' => []])->assertStatus(422);
        $this->withToken($key)->postJson('/api/finax/users', [])->assertStatus(422);
        $this->assertTrue($user->fresh()->is_active);
    }

    public function test_page_creates_a_code_once_and_unlinks(): void
    {
        $tenant = $this->makeTenant();
        $this->actingAs($this->makeUser($tenant));
        $this->actAsTenant($tenant);
        Filament::setCurrentPanel('app');

        $page = Livewire::test(FinaxLink::class)->assertSee('Finax qoşulmayıb')->callAction('createCode');
        $code = $page->get('code');
        $page->assertSee($code);
        Livewire::test(FinaxLink::class)->assertDontSee($code)->assertSee('Kod yalnız yaradılanda göstərilir');

        $this->pair($code)->assertCreated();
        $this->actAsTenant($tenant);
        $page->call('$refresh')->assertDontSee($code)->assertSee('Nümunə MMC')->callAction('unlink')->assertSee('Finax qoşulmayıb');
        $this->assertFalse($this->connectionOf($tenant)->is_active);
    }

    public function test_page_needs_permission_and_only_admin_hands_out_keys(): void
    {
        $tenant = $this->makeTenant();
        $this->link($tenant);
        $this->actAsTenant($tenant);
        $role = Role::create(['name' => 'integrator', 'guard_name' => 'web', 'tenant_id' => $tenant->id]);
        $role->syncPermissions(['integrations.view', 'integrations.manage']);
        Filament::setCurrentPanel('app');

        $this->actingAs($this->makeUser($tenant, ['integrator']));
        Livewire::test(FinaxLink::class)->assertOk()->assertActionHidden('createCode')->assertActionVisible('unlink');
        $this->assertFalse(ApiClientResource::canRotate(ApiClient::query()->sole()));
        $erp = new ApiClient(['name' => 'ERP', 'scopes' => []]);
        $erp->issueKey();
        $erp->save();
        $this->assertTrue(ApiClientResource::canRotate($erp));

        $this->actingAs($this->makeUser($tenant, ['dispatcher']));
        $this->get(FinaxLink::getUrl(panel: 'app'))->assertForbidden();
    }

    /** Real answers for the Finax side; written only when FINAX_FIXTURES names a directory. */
    public function test_answers_match_the_contract_fixtures(): void
    {
        $tenant = $this->makeTenant(attributes: ['name' => 'Nümunə Logistika']);
        $this->actAsTenant($tenant);
        Warehouse::query()->create(['code' => 'MAIN', 'name' => 'Əsas anbar']);
        $this->managed($tenant, 1);
        $this->managed($tenant, 2);
        $foreign = $this->makeUser($this->makeTenant(), attributes: ['email' => 'taken@example.test']);

        $pair = $this->pair($this->newCode($tenant))->assertCreated()->json();
        $key = $pair['data']['api_key'];
        $fixtures = [
            'pair' => $pair,
            'status' => $this->withToken($key)->getJson('/api/finax/status')->assertOk()->json(),
            'users' => $this->withToken($key)->postJson('/api/finax/users', ['users' => [
                $this->user(1), $this->user(3), $this->user(4, ['email' => $foreign->email]),
            ]])->assertOk()->json(),
            'pair_error' => $this->pair('WRONG')->assertStatus(422)->json(),
        ];
        $this->assertSame(['tenant', 'modules', 'roles', 'app_url', 'warehouses'], array_keys($fixtures['status']['data']));
        $this->assertSame(['updated', 'disabled', 'pending', 'errors'], array_keys($fixtures['users']['data']));

        foreach (['cid' => 'fx_000000000000000000000000', 'api_key' => 'qsl_0000000000_'.str_repeat('0', 40),
            'sso_secret' => str_repeat('a', 64), 'hook_secret' => str_repeat('b', 64)] as $field => $fake) {
            $this->assertSame(strlen($fake), strlen($pair['data'][$field]));
            $fixtures['pair']['data'][$field] = $fake;
        }
        if ($dir = getenv('FINAX_FIXTURES')) {
            foreach ($fixtures as $name => $json) {
                file_put_contents("{$dir}/{$name}.json", json_encode($json, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)."\n");
            }
        }
    }
}
