<?php

namespace App\Services\Webhooks;

use App\Jobs\DeliverWebhook;
use App\Models\WebhookDelivery;
use App\Models\WebhookEndpoint;
use App\Support\Tenancy\CurrentTenant;
use Illuminate\Support\Str;

class WebhookDispatcher
{
    public function __construct(private CurrentTenant $current)
    {
    }

    /**
     * Queue an event for every active endpoint of the current tenant that
     * subscribes to it. Delivery happens after the DB transaction commits.
     *
     * @param  array<string, mixed>  $data
     */
    public function dispatch(string $event, array $data): void
    {
        $tenant = $this->current->get();
        if ($tenant === null) {
            return;
        }

        $endpoints = WebhookEndpoint::query()->where('is_active', true)->get()
            ->filter(fn (WebhookEndpoint $endpoint) => $endpoint->subscribesTo($event));

        foreach ($endpoints as $endpoint) {
            $this->dispatchTo($endpoint, $event, $data);
        }
    }

    /** @param  array<string, mixed>  $data */
    public function dispatchTo(WebhookEndpoint $endpoint, string $event, array $data): WebhookDelivery
    {
        $tenant = $this->current->getOrFail();
        $eventId = (string) Str::uuid();

        $delivery = WebhookDelivery::query()->create([
            'webhook_endpoint_id' => $endpoint->id,
            'event_id' => $eventId,
            'event' => $event,
            'payload' => [
                'id' => $eventId,
                'event' => $event,
                'created_at' => now()->toIso8601String(),
                'tenant' => $tenant->slug,
                'data' => $data,
            ],
            'status' => WebhookDelivery::STATUS_PENDING,
            'next_attempt_at' => now(),
        ]);

        DeliverWebhook::dispatch($delivery->id, $tenant->id)->afterCommit();

        return $delivery;
    }

    /** Header value: t=<unix>,v1=<hex hmac-sha256 of "<t>.<body>">. */
    public static function sign(string $secret, string $body, int $timestamp): string
    {
        return 't='.$timestamp.',v1='.hash_hmac('sha256', $timestamp.'.'.$body, $secret);
    }
}
