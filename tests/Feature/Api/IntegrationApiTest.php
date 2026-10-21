<?php

namespace Tests\Feature\Api;

use App\Enums\OrderStatus;
use App\Jobs\DeliverWebhook;
use App\Models\ApiClient;
use App\Models\Order;
use App\Models\Tenant;
use App\Models\WebhookDelivery;
use App\Models\WebhookEndpoint;
use App\Services\Orders\OrderService;
use App\Services\Webhooks\WebhookDispatcher;
use App\Support\Modules;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class IntegrationApiTest extends TestCase
{
    use RefreshDatabase;

    private function client(Tenant $tenant, array $scopes = ['master:read', 'master:write', 'orders:read', 'orders:write'], array $attrs = []): string
    {
        $this->actAsTenant($tenant);
        $client = new ApiClient(['name' => 'ERP', 'scopes' => $scopes, ...$attrs]);
        $key = $client->issueKey();
        $client->save();
        $this->actAsTenant(null);

        return $key;
    }

    private function orderPayload(array $overrides = []): array
    {
        $lines = $overrides['lines'] ?? null;
        unset($overrides['lines']);

        $payload = array_replace_recursive([
            'external_id' => 'ORF-1001',
            'customer' => ['code' => 'C-001', 'name' => 'Bravo Market #12', 'lat' => 40.4093, 'lng' => 49.8671],
            'delivery_date' => now()->addDay()->toDateString(),
            'payment_method' => 'cash',
            'lines' => [
                ['sku' => 'SKU-1', 'name' => 'Su 0.5L', 'quantity' => 24, 'unit_price' => 0.5],
                ['sku' => 'SKU-2', 'name' => 'Çay 100q', 'quantity' => 10, 'unit_price' => 3.2],
            ],
        ], $overrides);

        return $lines === null ? $payload : ['lines' => $lines] + $payload;
    }

    public function test_requests_without_a_valid_key_are_rejected(): void
    {
        $this->getJson('/api/v1/ping')->assertUnauthorized();
        $this->getJson('/api/v1/ping', ['X-Api-Key' => 'qsl_aaaaaaaaaa_'.str_repeat('b', 40)])->assertUnauthorized();
    }

    public function test_scope_is_enforced(): void
    {
        $key = $this->client($this->makeTenant(), ['orders:read']);

        $this->getJson('/api/v1/orders', ['X-Api-Key' => $key])->assertOk();
        $this->postJson('/api/v1/orders', $this->orderPayload(), ['X-Api-Key' => $key])
            ->assertForbidden()->assertJsonPath('error.code', 'insufficient_scope');
    }

    public function test_tenant_without_integrations_module_is_rejected(): void
    {
        $key = $this->client($this->makeTenant([Modules::RMS]));

        $this->getJson('/api/v1/ping', ['X-Api-Key' => $key])->assertForbidden();
    }

    public function test_ip_allowlist_is_enforced(): void
    {
        $key = $this->client($this->makeTenant(), attrs: ['ip_allowlist' => ['10.1.2.3']]);

        $this->getJson('/api/v1/ping', ['X-Api-Key' => $key])->assertForbidden();
    }

    public function test_order_is_created_then_replaced_by_external_id(): void
    {
        $tenant = $this->makeTenant();
        $key = $this->client($tenant);

        $this->postJson('/api/v1/orders', $this->orderPayload(), ['X-Api-Key' => $key])
            ->assertCreated()
            ->assertJsonPath('data.external_id', 'ORF-1001')
            ->assertJsonPath('data.status', 'new')
            ->assertJsonPath('data.total_amount', 44)
            ->assertJsonPath('data.cod_amount', 44)
            ->assertJsonCount(2, 'data.lines');

        $this->postJson('/api/v1/orders', $this->orderPayload(['lines' => [['sku' => 'SKU-1', 'quantity' => 1, 'unit_price' => 2]]]), ['X-Api-Key' => $key])
            ->assertOk()
            ->assertJsonCount(1, 'data.lines');

        $this->actAsTenant($tenant);
        $this->assertSame(1, Order::count());
        $this->assertSame(2.0, (float) Order::first()->total_amount);
    }

    public function test_order_in_progress_cannot_be_replaced(): void
    {
        $tenant = $this->makeTenant();
        $key = $this->client($tenant);
        $this->postJson('/api/v1/orders', $this->orderPayload(), ['X-Api-Key' => $key])->assertCreated();

        $this->actAsTenant($tenant);
        app(OrderService::class)->transition(Order::first(), OrderStatus::Planned);
        $this->actAsTenant(null);

        $this->postJson('/api/v1/orders', $this->orderPayload(), ['X-Api-Key' => $key])
            ->assertStatus(409)->assertJsonPath('error.code', 'order_locked');
    }

    public function test_orders_are_isolated_between_tenants(): void
    {
        $a = $this->makeTenant();
        $b = $this->makeTenant();
        $keyA = $this->client($a);
        $keyB = $this->client($b);

        $id = $this->postJson('/api/v1/orders', $this->orderPayload(), ['X-Api-Key' => $keyA])->json('data.id');

        $this->getJson("/api/v1/orders/{$id}", ['X-Api-Key' => $keyB])->assertNotFound();
        $this->getJson('/api/v1/orders', ['X-Api-Key' => $keyB])->assertJsonCount(0, 'data');
        $this->getJson("/api/v1/orders/{$id}", ['X-Api-Key' => $keyA])->assertOk();
    }

    public function test_idempotency_key_replays_and_detects_reuse(): void
    {
        $key = $this->client($this->makeTenant());
        $headers = ['X-Api-Key' => $key, 'Idempotency-Key' => 'abc-123'];

        $first = $this->postJson('/api/v1/orders', $this->orderPayload(), $headers)->assertCreated();
        $this->postJson('/api/v1/orders', $this->orderPayload(), $headers)
            ->assertCreated()
            ->assertHeader('Idempotent-Replayed', 'true')
            ->assertJsonPath('data.id', $first->json('data.id'));

        $this->postJson('/api/v1/orders', $this->orderPayload(['notes' => 'different']), $headers)
            ->assertStatus(422)->assertJsonPath('error.code', 'idempotency_key_reused');
    }

    public function test_batch_reports_per_item_results(): void
    {
        $key = $this->client($this->makeTenant());

        $this->postJson('/api/v1/customers/batch', ['items' => [
            ['code' => 'C-1', 'name' => 'One'],
            ['code' => 'C-2'],
            ['code' => 'C-1', 'name' => 'One (renamed)'],
        ]], ['X-Api-Key' => $key])
            ->assertOk()
            ->assertJsonPath('summary', ['created' => 1, 'updated' => 1, 'failed' => 1])
            ->assertJsonPath('results.1.status', 'error');
    }

    public function test_cancel_and_events(): void
    {
        $key = $this->client($this->makeTenant());
        $id = $this->postJson('/api/v1/orders', $this->orderPayload(), ['X-Api-Key' => $key])->json('data.id');

        $this->postJson("/api/v1/orders/{$id}/cancel", ['note' => 'ERP cancelled'], ['X-Api-Key' => $key])
            ->assertOk()->assertJsonPath('data.status', 'cancelled');
        $this->postJson("/api/v1/orders/{$id}/cancel", [], ['X-Api-Key' => $key])->assertOk();
        $this->getJson("/api/v1/orders/{$id}/events", ['X-Api-Key' => $key])->assertJsonCount(2, 'data');
    }

    public function test_webhook_is_signed_and_delivered(): void
    {
        Http::fake(['https://erp.example.com/*' => Http::response('ok')]);
        Queue::fake();

        $tenant = $this->makeTenant();
        $this->actAsTenant($tenant);
        $endpoint = WebhookEndpoint::create(['name' => 'ERP', 'url' => 'https://erp.example.com/hook', 'secret' => 'shh', 'events' => ['order.created']]);
        config(['integrations.allow_private_webhooks' => true]); // no DNS in tests
        $key = $this->client($tenant);

        $this->postJson('/api/v1/orders', $this->orderPayload(), ['X-Api-Key' => $key])->assertCreated();

        $this->actAsTenant($tenant);
        $delivery = WebhookDelivery::sole();
        $this->assertSame('order.created', $delivery->event);
        Queue::assertPushed(DeliverWebhook::class);

        (new DeliverWebhook($delivery->id, $tenant->id))->handle(app(\App\Support\Tenancy\CurrentTenant::class));

        Http::assertSent(function ($request) {
            [$t, $v1] = explode(',', $request->header('X-QSL-Signature')[0]);
            $expected = WebhookDispatcher::sign('shh', $request->body(), (int) substr($t, 2));

            return $request->header('X-QSL-Signature')[0] === $expected && str_starts_with($v1, 'v1=');
        });
        $this->assertSame('success', $delivery->fresh()->status);
        $this->assertSame(0, $endpoint->fresh()->consecutive_failures);
    }

    public function test_webhooks_to_private_addresses_are_blocked(): void
    {
        $this->assertFalse(\App\Support\Http\OutboundUrlGuard::isAllowed('http://127.0.0.1/hook'));
        $this->assertFalse(\App\Support\Http\OutboundUrlGuard::isAllowed('http://10.0.0.5/hook'));
        $this->assertFalse(\App\Support\Http\OutboundUrlGuard::isAllowed('file:///etc/passwd'));
        $this->assertFalse(\App\Support\Http\OutboundUrlGuard::isAllowed('http://user:pw@8.8.8.8/'));
    }
}
