<?php

namespace App\Jobs;

use App\Models\Tenant;
use App\Models\WebhookDelivery;
use App\Models\WebhookEndpoint;
use App\Services\Webhooks\WebhookDispatcher;
use App\Support\Http\OutboundUrlGuard;
use App\Support\Tenancy\CurrentTenant;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Http;
use Throwable;

class DeliverWebhook implements ShouldQueue
{
    use Queueable;

    public int $tries = 1; // retries are scheduled by us, with backoff

    public function __construct(public int $deliveryId, public int $tenantId)
    {
    }

    public function handle(CurrentTenant $current): void
    {
        $tenant = Tenant::find($this->tenantId);
        if ($tenant === null || ! $tenant->isLicenseValid()) {
            return;
        }

        $current->runAs($tenant, function () {
            $delivery = WebhookDelivery::query()->with('endpoint')->find($this->deliveryId);
            if ($delivery === null || $delivery->status === WebhookDelivery::STATUS_SUCCESS) {
                return;
            }

            $this->attempt($delivery, $delivery->endpoint);
        });
    }

    private function attempt(WebhookDelivery $delivery, ?WebhookEndpoint $endpoint): void
    {
        if ($endpoint === null || ! $endpoint->is_active) {
            $delivery->update(['status' => WebhookDelivery::STATUS_FAILED, 'last_error' => 'Endpoint disabled', 'next_attempt_at' => null]);

            return;
        }

        $body = json_encode($delivery->payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $timestamp = time();
        $delivery->attempts++;

        try {
            $response = Http::timeout(config('integrations.webhook_timeout'))
                ->withoutRedirecting()
                ->withOptions(OutboundUrlGuard::pinnedOptions($endpoint->url))
                ->withHeaders([
                    'Content-Type' => 'application/json',
                    'User-Agent' => 'QSLogistics-Webhooks/1.0',
                    'X-QSL-Event' => $delivery->event,
                    'X-QSL-Delivery' => $delivery->event_id,
                    'X-QSL-Signature' => WebhookDispatcher::sign($endpoint->secret, $body, $timestamp),
                ])
                ->withBody($body, 'application/json')
                ->post($endpoint->url);

            $delivery->response_status = $response->status();
            $delivery->response_body = mb_substr($response->body(), 0, 2000);

            if ($response->successful()) {
                $delivery->forceFill(['status' => WebhookDelivery::STATUS_SUCCESS, 'delivered_at' => now(), 'next_attempt_at' => null, 'last_error' => null])->save();
                $endpoint->forceFill(['consecutive_failures' => 0])->save();

                return;
            }

            $this->recordFailure($delivery, $endpoint, 'HTTP '.$response->status());
        } catch (Throwable $e) {
            $this->recordFailure($delivery, $endpoint, mb_substr($e->getMessage(), 0, 500));
        }
    }

    private function recordFailure(WebhookDelivery $delivery, WebhookEndpoint $endpoint, string $error): void
    {
        $delay = WebhookDelivery::BACKOFF[$delivery->attempts - 1] ?? null;

        $delivery->forceFill([
            'last_error' => $error,
            'status' => $delay === null ? WebhookDelivery::STATUS_FAILED : WebhookDelivery::STATUS_PENDING,
            'next_attempt_at' => $delay === null ? null : now()->addSeconds($delay),
        ])->save();

        $endpoint->increment('consecutive_failures');
        if ($endpoint->consecutive_failures >= WebhookEndpoint::MAX_CONSECUTIVE_FAILURES) {
            $endpoint->forceFill(['is_active' => false, 'disabled_at' => now()])->save();
        }

        if ($delay !== null) {
            self::dispatch($delivery->id, $this->tenantId)->delay($delay);
        }
    }
}
