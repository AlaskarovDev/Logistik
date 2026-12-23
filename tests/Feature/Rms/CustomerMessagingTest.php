<?php

namespace Tests\Feature\Rms;

use App\Enums\StopStatus;
use App\Filament\App\Pages\CompanySettings;
use App\Filament\App\Resources\CustomerMessages\CustomerMessageResource;
use App\Filament\App\Resources\CustomerMessages\Pages\ListCustomerMessages;
use App\Filament\App\Resources\MessagingChannels\MessagingChannelResource;
use App\Filament\App\Resources\MessagingChannels\Pages\CreateMessagingChannel;
use App\Filament\App\Resources\MessagingChannels\Pages\EditMessagingChannel;
use App\Jobs\SendCustomerMessage;
use App\Models\Customer;
use App\Models\CustomerMessage;
use App\Models\Driver;
use App\Models\MessagingChannel;
use App\Models\Tenant;
use App\Models\Trip;
use App\Models\Vehicle;
use App\Models\Warehouse;
use App\Services\Delivery\DeliveryService;
use App\Services\Messaging\CustomerNotifier;
use App\Services\Orders\OrderService;
use App\Services\Routing\PlanningService;
use App\Support\Phone;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Tests\TestCase;

class CustomerMessagingTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $tenant;

    protected function setUp(): void
    {
        parent::setUp();
        config(['integrations.routing.vroom_url' => null, 'integrations.routing.osrm_url' => null, 'integrations.allow_private_webhooks' => true]);
        $this->travelTo(now()->setTime(8, 0)); // 12:00 in Baku
        $this->tenant = $this->makeTenant(attributes: ['name' => 'Şəhər Logistika', 'timezone' => 'Asia/Baku']);
        $this->actAsTenant($this->tenant);
    }

    private function http(array $settings = [], array $attributes = []): MessagingChannel
    {
        return MessagingChannel::create(['name' => 'SMS', 'driver' => 'http', 'settings' => [
            'url' => 'https://sms.test/send', 'method' => 'POST', 'format' => 'json', 'login' => 'qs', 'secret' => 'S"ecret',
            'body' => '{"l":"{login}","p":"{secret}","to":"{to}","text":"{text}"}', ...$settings,
        ], ...$attributes]);
    }

    private function trip(array $customers = []): Trip
    {
        $warehouse = Warehouse::firstOrCreate(['code' => 'W'], ['name' => 'Depot', 'lat' => 40.38, 'lng' => 49.85]);
        $ids = [];
        foreach ([1, 2] as $i) {
            Customer::create(['code' => "C{$i}", 'name' => "Market {$i}", 'phone' => "050 000 00 0{$i}", 'lat' => 40.38 + $i / 50, 'lng' => 49.86, ...($customers[$i] ?? [])]);
            $ids[] = app(OrderService::class)->upsert(['customer_code' => "C{$i}", 'number' => "S-{$i}", 'lines' => [['name' => 'Su', 'quantity' => 1, 'unit_price' => 1]]], 'manual')[0]->id;
        }
        $trip = app(PlanningService::class)->createTrip(today(), $warehouse, Vehicle::create(['plate' => '10-AA-001']), Driver::create(['code' => 'D', 'name' => 'Elçin', 'allow_remote_delivery' => true]), $ids);
        app(PlanningService::class)->markReady($trip);

        return $trip;
    }

    private function finish(Trip $trip, int $index, string $outcome = 'delivered'): void
    {
        $stop = $trip->stops()->with(['orders', 'trip'])->get()[$index];
        \App\Models\Reason::firstOrCreate(['kind' => 'delivery_failed', 'code' => 'closed'], ['name' => 'Bağlı']);
        app(DeliveryService::class)->complete($stop, $trip->driver, ['client_uuid' => (string) Str::uuid(),
            'orders' => $stop->orders->map(fn ($o) => ['order_id' => $o->id, 'outcome' => $outcome, 'reason_code' => $outcome === 'failed' ? 'closed' : null])->all()]);
    }

    public function test_local_phone_numbers_get_the_country_code(): void
    {
        foreach (['0501234567' => '994501234567', '050 123-45-67' => '994501234567', '50 123 45 67' => '994501234567', '+994 50 123 45 67' => '994501234567',
            '00994501234567' => '994501234567', '+90 532 000 00 00' => '905320000000', '0501234567 / 0551112233' => '994501234567',
            '1234567' => null, '+99450123' => null, '' => null, 'yoxdur' => null] as $raw => $expected) {
            $this->assertSame($expected, Phone::international((string) $raw), (string) $raw);
        }
    }

    public function test_customers_are_told_when_the_trip_leaves_and_when_they_are_next(): void
    {
        Http::fake(['sms.test/*' => Http::response('OK')]);
        $this->http();
        $trip = $this->trip();
        app(PlanningService::class)->start($trip);

        $this->assertSame(2, CustomerMessage::where('event', 'dispatched')->where('status', 'sent')->count());
        $first = $trip->stops()->first();
        Http::assertSent(function (Request $r) use ($first) {
            $body = json_decode($r->body(), true);

            return $body['p'] === 'S"ecret' && $body['to'] === '994500000001'
                && str_contains($body['text'], 'Seher Logistika: S-1') && str_contains($body['text'], '/t/'.$first->tracking_token);
        });

        $this->finish($trip, 0);
        $this->assertSame([$trip->stops()->get()[1]->id], CustomerMessage::where('event', 'next')->pluck('trip_stop_id')->all());
        $this->assertSame(0, CustomerMessage::where('event', 'delivered')->count(), 'off by default');

        $this->finish($trip, 1, 'failed');
        $this->assertSame(1, CustomerMessage::where('event', 'failed')->where('status', 'sent')->count());
        $this->assertSame(4, CustomerMessage::count());
        Http::assertSentCount(4);
    }

    public function test_no_channel_or_opted_out_customer_means_no_message(): void
    {
        Http::fake();
        $trip = $this->trip([1 => ['notify_delivery' => false], 2 => ['phone' => null]]);
        app(PlanningService::class)->start($trip);
        $this->assertSame(0, CustomerMessage::count());

        $this->http();
        app(CustomerNotifier::class)->tripStarted($trip);
        $this->assertSame(0, CustomerMessage::count());
        Http::assertNothingSent();
    }

    public function test_the_next_channel_is_used_when_the_first_rejects(): void
    {
        Http::fake(['sms.test/*' => Http::response('ERR balance'), 'graph.facebook.com/*' => Http::response(['messages' => [['id' => 'wamid.1']]])]);
        $sms = $this->http(['success_contains' => 'OK']);
        $wa = MessagingChannel::create(['name' => 'WA', 'driver' => 'whatsapp_cloud', 'sort' => 20, 'settings' => [
            'phone_number_id' => '111', 'secret' => 'token', 'language' => 'az', 'templates' => ['dispatched' => 'yola_dusdu'], 'params' => 'company,eta',
        ]]);
        app(PlanningService::class)->start($this->trip([2 => ['phone' => null]]));

        $message = CustomerMessage::sole();
        $this->assertSame(['sent', $wa->id, 'wamid.1'], [$message->status, $message->messaging_channel_id, $message->provider_id]);
        $this->assertStringContainsString('ERR balance', $sms->fresh()->last_error);
        Http::assertSent(fn (Request $r) => str_contains($r->url(), 'graph.facebook.com/v26.0/111/messages') && $r->hasHeader('Authorization', 'Bearer token')
            && $r['template']['name'] === 'yola_dusdu' && $r['template']['components'][0]['parameters'][0]['text'] === 'Şəhər Logistika'
            && count($r['template']['components'][0]['parameters']) === 2);
    }

    public function test_failures_are_retried_then_given_up_and_never_show_the_secret(): void
    {
        Http::fake(['sms.test/*' => Http::response('bad key S"ecret', 500)]);
        $this->http();
        Queue::fake();
        app(PlanningService::class)->start($this->trip([2 => ['phone' => null]]));
        $message = CustomerMessage::sole();
        foreach ([1, 2, 3] as $attempt) {
            (new SendCustomerMessage($message->id, $this->tenant->id))->handle(app(\App\Support\Tenancy\CurrentTenant::class));
            $this->assertSame(['pending', $attempt], [$message->refresh()->status, $message->attempts]);
        }
        (new SendCustomerMessage($message->id, $this->tenant->id))->handle(app(\App\Support\Tenancy\CurrentTenant::class));
        $this->assertSame('failed', $message->refresh()->status);
        $this->assertStringContainsString('HTTP 500', $message->last_error);
        $this->assertStringNotContainsString('S"ecret', $message->last_error);
    }

    public function test_quiet_hours_postpone_and_an_outdated_message_is_skipped(): void
    {
        Http::fake(['sms.test/*' => Http::response('OK')]);
        $this->http();
        $trip = $this->trip([2 => ['phone' => null]]);
        $this->travelTo(now()->setTime(1, 30)); // 05:30 in Baku
        Queue::fake();
        app(PlanningService::class)->start($trip);
        $message = CustomerMessage::sole();
        $this->assertSame('08:00', $message->next_attempt_at->timezone('Asia/Baku')->format('H:i'));

        $trip->stops()->first()->forceFill(['status' => StopStatus::Completed])->save();
        (new SendCustomerMessage($message->id, $this->tenant->id))->handle(app(\App\Support\Tenancy\CurrentTenant::class));
        $this->assertSame('skipped', $message->refresh()->status);
        Http::assertNothingSent();
    }

    public function test_panel_keeps_the_secret_and_resends_a_failed_message(): void
    {
        Http::fake(['sms.test/*' => Http::response('OK')]);
        $this->actingAs($this->makeUser($this->tenant));
        Filament::setCurrentPanel('app');

        Livewire::test(CreateMessagingChannel::class)
            ->fillForm(['name' => 'SMS', 'driver' => 'http', 'sort' => 1, 'settings.url' => 'https://sms.test/send?to={to}', 'settings.method' => 'POST',
                'settings.format' => 'form', 'settings.body' => 'k={secret}&t={text}', 'settings.secret' => 'gizli-1'])
            ->call('create')->assertHasNoFormErrors();
        $channel = MessagingChannel::sole();
        $this->assertSame('gizli-1', $channel->setting('secret'));
        $this->assertStringNotContainsString('gizli-1', (string) $channel->getRawOriginal('settings'));

        $this->get(MessagingChannelResource::getUrl('edit', ['record' => $channel]))->assertOk()->assertDontSee('gizli-1');
        Livewire::test(EditMessagingChannel::class, ['record' => $channel->id])->fillForm(['name' => 'SMS 2'])->call('save')->assertHasNoFormErrors();
        $this->assertSame(['SMS 2', 'gizli-1'], [$channel->refresh()->name, $channel->setting('secret')]);

        $trip = $this->trip([1 => ['phone' => '12'], 2 => ['phone' => null]]);
        app(PlanningService::class)->start($trip);
        $message = CustomerMessage::sole();
        $this->assertSame('failed', $message->status);
        Customer::where('code', 'C1')->update(['phone' => '0551112233']);
        $this->get(CustomerMessageResource::getUrl())->assertOk()->assertSee('Market 1');
        Livewire::test(ListCustomerMessages::class)->callTableAction('resend', $message)->assertNotified();
        $this->assertSame(['sent', '994551112233'], [$message->refresh()->status, $message->phone]);
        Http::assertSent(fn (Request $r) => $r->url() === 'https://sms.test/send?to=994551112233' && str_starts_with($r->body(), 'k=gizli-1&t=Seher%20Logistika'));

        Livewire::test(CompanySettings::class)->set('data.settings.messaging.templates.dispatched.enabled', false)->call('save')->assertHasNoErrors();
        $this->assertFalse((bool) $this->tenant->refresh()->setting('messaging.templates.dispatched.enabled'));
    }

    public function test_messages_are_private_to_the_tenant_and_permission(): void
    {
        $channel = $this->http();
        $other = $this->makeTenant();
        $this->actAsTenant($other);
        $this->assertSame(0, MessagingChannel::count());
        $this->actingAs($this->makeUser($other))->get(MessagingChannelResource::getUrl('edit', ['record' => $channel->id], panel: 'app'))->assertNotFound();

    }

    public function test_a_dispatcher_sees_messages_but_not_channels(): void
    {
        $this->actingAs($this->makeUser($this->tenant, ['dispatcher']))->get(CustomerMessageResource::getUrl(panel: 'app'))->assertOk();
        $this->get(MessagingChannelResource::getUrl(panel: 'app'))->assertForbidden();
    }
}
