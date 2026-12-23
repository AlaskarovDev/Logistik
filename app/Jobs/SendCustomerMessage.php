<?php

namespace App\Jobs;

use App\Models\CustomerMessage;
use App\Models\MessagingChannel;
use App\Models\Tenant;
use App\Services\Messaging\ChannelSender;
use App\Services\Messaging\CustomerNotifier;
use App\Support\Tenancy\CurrentTenant;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Cache;
use Throwable;

class SendCustomerMessage implements ShouldQueue
{
    use Queueable;

    public int $tries = 1; // retries are scheduled by us, with backoff

    public function __construct(public int $messageId, public int $tenantId)
    {
    }

    public function handle(CurrentTenant $current): void
    {
        $tenant = Tenant::find($this->tenantId);
        if ($tenant === null || ! $tenant->isLicenseValid()) {
            return;
        }

        // A re-queued copy must not send the same SMS twice.
        Cache::lock("customer-message:{$this->messageId}", 120)->get(fn () => $current->runAs($tenant, function () {
            $message = CustomerMessage::query()->find($this->messageId);
            if ($message !== null && $message->status === CustomerMessage::PENDING) {
                $this->attempt($message);
            }
        }));
    }

    private function attempt(CustomerMessage $message): void
    {
        $notifier = app(CustomerNotifier::class);
        if (! $notifier->isRelevant($message)) {
            $message->update(['status' => CustomerMessage::SKIPPED, 'next_attempt_at' => null, 'last_error' => __('Göndərilənə qədər çatdırılma bitdi.')]);

            return;
        }

        $template = null;
        if ($message->stop !== null) {
            $message->body = $notifier->render($message->stop, $message->event); // the ETA may have moved
            $template = ['event' => $message->event, 'params' => $notifier->params($message->stop)];
        }

        $message->attempts++;
        $errors = [];
        foreach (MessagingChannel::query()->where('is_active', true)->orderBy('sort')->orderBy('id')->get() as $channel) {
            try {
                $providerId = app(ChannelSender::class)->send($channel, $message->phone, $message->body, $template);
                $channel->forceFill(['last_status' => 'ok', 'last_error' => null, 'last_used_at' => now()])->save();
                $message->fill([
                    'status' => CustomerMessage::SENT, 'sent_at' => now(), 'next_attempt_at' => null, 'last_error' => null,
                    'provider_id' => $providerId ? mb_substr($providerId, 0, 120) : null, 'messaging_channel_id' => $channel->id,
                ])->save();

                return;
            } catch (Throwable $e) {
                $error = mb_substr($e->getMessage(), 0, 500);
                $channel->forceFill(['last_status' => 'error', 'last_error' => $error, 'last_used_at' => now()])->save();
                $errors[] = "{$channel->name}: {$error}";
            }
        }

        $delay = $errors === [] ? null : (CustomerMessage::BACKOFF[$message->attempts - 1] ?? null);
        $message->fill([
            'status' => $delay === null ? CustomerMessage::FAILED : CustomerMessage::PENDING,
            'next_attempt_at' => $delay === null ? null : now()->addSeconds($delay),
            'last_error' => $errors === [] ? __('Aktiv kanal yoxdur.') : implode("\n", $errors),
        ])->save();
        if ($delay !== null) {
            self::dispatch($message->id, $this->tenantId)->delay($delay);
        }
    }
}
