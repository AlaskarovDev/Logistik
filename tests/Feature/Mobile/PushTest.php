<?php

namespace Tests\Feature\Mobile;

use App\Enums\TripStatus;
use App\Jobs\SendPush;
use App\Models\Driver;
use App\Models\MobileDevice;
use App\Models\Tenant;
use App\Models\Trip;
use App\Models\User;
use App\Models\Vehicle;
use App\Models\Warehouse;
use App\Services\Push\FcmClient;
use App\Services\Push\FcmException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Mockery;
use Tests\TestCase;

class PushTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $tenant;

    private User $user;

    private Driver $driver;

    private Trip $trip;

    protected function setUp(): void
    {
        parent::setUp();
        $this->tenant = $this->makeTenant();
        $this->user = $this->makeUser($this->tenant, ['driver'], ['email' => 'driver@test.az']);
        $this->actAsTenant($this->tenant);

        $this->driver = $this->makeDriver('D1', $this->user);
        $this->trip = new Trip([
            'number' => 'T-1', 'planned_date' => today(), 'driver_id' => $this->driver->id,
            'warehouse_id' => Warehouse::create(['code' => 'W', 'name' => 'Depot'])->id,
            'vehicle_id' => Vehicle::create(['plate' => '10-AB-123', 'capacity_kg' => 1000])->id,
        ]);
        $this->trip->save();
    }

    private function makeDriver(string $code, User $user): Driver
    {
        $driver = Driver::create(['code' => $code, 'name' => $code]);
        $driver->forceFill(['user_id' => $user->id])->save();

        return $driver;
    }

    private function setStatus(TripStatus $status): void
    {
        $this->trip->status = $status;
        $this->trip->save();
    }

    private function fakeFcm(bool $configured = true): Mockery\MockInterface
    {
        return $this->mock(FcmClient::class, fn ($mock) => $mock->shouldReceive('isConfigured')->andReturn($configured));
    }

    /** @return list<array{int, string}> */
    private function pushes(): array
    {
        return Queue::pushed(SendPush::class)->map(fn (SendPush $job) => [$job->userId, $job->data['type']])->all();
    }

    public function test_driver_is_told_about_assignment_reassignment_and_withdrawal(): void
    {
        $this->fakeFcm();
        Queue::fake([SendPush::class]);
        $otherUser = $this->makeUser($this->tenant, ['driver']);
        $other = $this->makeDriver('D2', $otherUser);

        $this->trip->update(['notes' => 'draft edits are silent']);
        $this->assertSame([], $this->pushes());

        $this->setStatus(TripStatus::Ready);
        $this->trip->update(['notes' => 'other edits are silent']);
        $this->assertSame([[$this->user->id, 'trip_assigned']], $this->pushes());

        $this->trip->update(['driver_id' => $other->id]);
        $this->setStatus(TripStatus::Draft);
        $this->assertSame([
            [$this->user->id, 'trip_assigned'],
            [$otherUser->id, 'trip_assigned'],
            [$this->user->id, 'trip_withdrawn'],
            [$otherUser->id, 'trip_withdrawn'],
        ], $this->pushes());
    }

    public function test_starting_a_trip_is_silent(): void
    {
        $this->fakeFcm();
        Queue::fake([SendPush::class]);
        $this->setStatus(TripStatus::Ready);
        $this->setStatus(TripStatus::InProgress);

        $this->assertSame([[$this->user->id, 'trip_assigned']], $this->pushes());
    }

    public function test_nothing_is_queued_without_credentials(): void
    {
        $this->fakeFcm(configured: false);
        Queue::fake([SendPush::class]);
        $this->setStatus(TripStatus::Ready);

        Queue::assertNothingPushed();
    }

    public function test_push_reaches_unblocked_devices_and_forgets_dead_tokens(): void
    {
        foreach (['live' => false, 'dead' => false, 'blocked' => true] as $token => $blocked) {
            MobileDevice::create(['user_id' => $this->user->id, 'device_id' => $token, 'push_token' => $token, 'is_blocked' => $blocked]);
        }
        $fcm = $this->fakeFcm();
        $fcm->shouldReceive('send')->once()->withSomeOfArgs('live')->andReturn(true);
        $fcm->shouldReceive('send')->once()->withSomeOfArgs('dead')->andReturn(false);

        SendPush::dispatchSync($this->tenant->id, $this->user->id, 'Başlıq', 'Mətn');

        $this->actAsTenant($this->tenant);
        $this->assertSame(['blocked', 'live'], MobileDevice::query()->whereNotNull('push_token')->orderBy('push_token')->pluck('push_token')->all());
    }

    public function test_fcm_client_signs_in_and_maps_responses(): void
    {
        // An explicit config keeps key generation working on Windows, where PHP ships none.
        $conf = tempnam(sys_get_temp_dir(), 'ssl');
        file_put_contents($conf, "[req]\ndistinguished_name = dn\n[dn]\n");
        $options = ['config' => $conf, 'private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA];
        openssl_pkey_export(openssl_pkey_new($options), $pem, null, $options);
        unlink($conf);
        $file = tempnam(sys_get_temp_dir(), 'fcm');
        file_put_contents($file, json_encode(['project_id' => 'demo', 'client_email' => 'push@demo.test', 'private_key' => $pem]));
        config(['services.fcm.credentials' => $file]);

        Http::fake([
            'oauth2.googleapis.com/*' => Http::response(['access_token' => 'google-token']),
            'fcm.googleapis.com/*' => Http::sequence()
                ->push(['name' => 'ok'])
                ->push(['error' => ['status' => 'NOT_FOUND', 'details' => [['errorCode' => 'UNREGISTERED']]]], 404)
                ->push(['error' => ['status' => 'UNAVAILABLE']], 503),
        ]);

        try {
            $fcm = app(FcmClient::class);
            $this->assertTrue($fcm->isConfigured());
            $this->assertTrue($fcm->send('t', 'Başlıq', 'Mətn', ['trip_id' => '5']));
            Http::assertSent(fn ($request) => $request->url() === 'https://fcm.googleapis.com/v1/projects/demo/messages:send'
                && $request->hasHeader('Authorization', 'Bearer google-token')
                && json_decode($request->body(), true)['message']['data'] === ['trip_id' => '5']);
            $this->assertFalse($fcm->send('t', 'a', 'b'));
            $this->expectException(FcmException::class);
            $fcm->send('t', 'a', 'b');
        } finally {
            unlink($file);
        }
    }

    public function test_push_token_follows_the_signed_in_account(): void
    {
        $this->actAsTenant(null);
        $login = fn (string $email) => ['Authorization' => 'Bearer '.$this->postJson('/api/mobile/v1/auth/login', [
            'email' => $email, 'password' => 'Secret-Pass-123', 'device_id' => 'phone',
        ])->assertOk()->json('token')];
        $tokenOf = fn (User $user) => MobileDevice::query()->withoutGlobalScopes()->where('user_id', $user->id)->value('push_token');

        $first = $login('driver@test.az');
        $this->postJson('/api/mobile/v1/me/push-token', ['push_token' => 'fcm-1'], $first)->assertOk();
        $this->assertSame('fcm-1', $tokenOf($this->user));

        // Somebody from another company signs in on the same phone.
        $otherTenant = $this->makeTenant();
        $second = $this->makeUser($otherTenant, ['driver'], ['email' => 'second@test.az']);
        auth()->forgetGuards();
        $headers = $login('second@test.az');
        $this->postJson('/api/mobile/v1/me/push-token', ['push_token' => 'fcm-1'], $headers)->assertOk();
        $this->assertNull($tokenOf($this->user));
        $this->assertSame('fcm-1', $tokenOf($second));

        $this->postJson('/api/mobile/v1/auth/logout', [], $headers)->assertOk();
        $this->assertNull($tokenOf($second));
    }
}
