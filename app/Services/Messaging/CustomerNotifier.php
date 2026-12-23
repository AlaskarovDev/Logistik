<?php

namespace App\Services\Messaging;

use App\Enums\StopStatus;
use App\Enums\TripStatus;
use App\Jobs\SendCustomerMessage;
use App\Models\CustomerMessage;
use App\Models\MessagingChannel;
use App\Models\Tenant;
use App\Models\Trip;
use App\Models\TripStop;
use App\Support\Phone;
use App\Support\Tenancy\CurrentTenant;
use Illuminate\Support\Carbon;

/**
 * Tells the receiver of a stop that the delivery left, is next, was handed
 * over or failed. Each event is sent at most once per stop; nothing is
 * created unless the tenant has an active channel.
 */
class CustomerNotifier
{
    public const EVENTS = [
        'dispatched' => 'Reys yola düşdü',
        'next' => 'Növbəti dayanacaq sizsiniz',
        'delivered' => 'Çatdırıldı',
        'failed' => 'Çatdırılmadı',
    ];

    public const PLACEHOLDERS = ['{company}', '{customer}', '{orders}', '{eta}', '{driver}', '{link}'];

    public function __construct(private CurrentTenant $current)
    {
    }

    /** @return array<string, array{enabled: bool, text: string}> */
    public static function defaults(): array
    {
        return [
            'dispatched' => ['enabled' => true, 'text' => '{company}: {orders} sifarişiniz yola çıxdı. Təxmini vaxt: {eta}. İzləmə: {link}'],
            'next' => ['enabled' => true, 'text' => '{company}: sürücü sizə gəlir, təxmini vaxt {eta}. İzləmə: {link}'],
            'delivered' => ['enabled' => false, 'text' => '{company}: {orders} sifarişiniz çatdırıldı. Təşəkkür edirik.'],
            'failed' => ['enabled' => true, 'text' => '{company}: {orders} sifarişinizi çatdıra bilmədik. Sizinlə əlaqə saxlayacağıq.'],
        ];
    }

    public function tripStarted(Trip $trip): void
    {
        if (! $this->isOn('dispatched')) {
            return;
        }
        foreach ($trip->stops()->with(['customer', 'orders'])->get() as $stop) {
            $this->notify($stop, 'dispatched');
        }
    }

    /** A stop got its outcome: tell that customer, and the one who is next. */
    public function stopCompleted(TripStop $stop): void
    {
        $event = $stop->status === StopStatus::Failed ? 'failed' : 'delivered';
        if ($this->isOn($event)) {
            $this->notify($stop, $event);
        }

        if ($this->isOn('next')) {
            $next = TripStop::query()->where('trip_id', $stop->trip_id)->where('status', StopStatus::Pending->value)
                ->orderBy('sequence')->first();
            if ($next !== null) {
                $this->notify($next, 'next');
            }
        }
    }

    public function notify(TripStop $stop, string $event): ?CustomerMessage
    {
        $stop->loadMissing(['customer', 'orders']);
        if ($stop->customer === null || ! $stop->customer->notify_delivery) {
            return null;
        }
        // The order may name another receiver than the customer card.
        $raw = $stop->orders->pluck('ship_to_phone')->filter()->first() ?? $stop->customer->phone;
        if (blank($raw)) {
            return null;
        }
        $phone = Phone::international($raw);
        $sendAt = $this->allowedAt(now());

        $message = CustomerMessage::query()->firstOrCreate(['trip_stop_id' => $stop->id, 'event' => $event], [
            'customer_id' => $stop->customer_id,
            'phone' => $phone ?? mb_substr($raw, 0, 32),
            'body' => $this->render($stop, $event),
            'status' => $phone ? CustomerMessage::PENDING : CustomerMessage::FAILED,
            'last_error' => $phone ? null : __('Telefon nömrəsi düzgün deyil.'),
            'next_attempt_at' => $phone ? $sendAt : null,
        ]);
        if ($message->wasRecentlyCreated && $phone) {
            SendCustomerMessage::dispatch($message->id, $this->current->id())->delay($sendAt->isFuture() ? $sendAt : null)->afterCommit();
        }

        return $message;
    }

    /** Is the message still true (it may have waited for quiet hours to end)? */
    public function isRelevant(CustomerMessage $message): bool
    {
        if (! in_array($message->event, ['dispatched', 'next'], true)) {
            return true;
        }
        $message->loadMissing('stop.trip');

        return $message->stop !== null && ! $message->stop->status->isDone() && $message->stop->trip?->status === TripStatus::InProgress;
    }

    public function render(TripStop $stop, string $event): string
    {
        $params = $this->params($stop);

        return trim(strtr($this->template($event)['text'], array_combine(array_map(fn ($k) => "{{$k}}", array_keys($params)), $params)));
    }

    /** @return array<string, string> */
    public function params(TripStop $stop): array
    {
        $stop->loadMissing(['customer', 'orders', 'trip.driver']);
        $tenant = $this->current->getOrFail();
        $numbers = $stop->orders->pluck('number');
        $eta = $stop->eta_at ?? $stop->planned_arrival_at;

        return [
            'company' => $tenant->name,
            'customer' => (string) $stop->customer?->name,
            'orders' => $numbers->take(3)->implode(', ').($numbers->count() > 3 ? ' +'.($numbers->count() - 3) : ''),
            'eta' => $eta ? $this->window($eta, $tenant) : __('gün ərzində'),
            'driver' => (string) $stop->trip?->driver?->name,
            'link' => route('track', $stop->tracking_token),
        ];
    }

    /** Quiet hours postpone a message to their end. */
    public function allowedAt(Carbon $at): Carbon
    {
        $tenant = $this->current->getOrFail();
        $from = (string) $tenant->setting('messaging.quiet_from', '21:00');
        $to = (string) $tenant->setting('messaging.quiet_to', '08:00');
        if ($from === '' || $to === '' || substr($from, 0, 5) === substr($to, 0, 5)) {
            return $at;
        }
        $local = $at->copy()->timezone($tenant->timezone);
        $time = $local->format('H:i');
        [$from, $to] = [substr($from, 0, 5), substr($to, 0, 5)];
        $quiet = $from < $to ? ($time >= $from && $time < $to) : ($time >= $from || $time < $to);
        if (! $quiet) {
            return $at;
        }
        $end = $local->copy()->setTimeFromTimeString($to);

        return ($end->lte($local) ? $end->addDay() : $end)->timezone($at->timezone);
    }

    /** @return array{enabled: bool, text: string} */
    private function template(string $event): array
    {
        $saved = (array) $this->current->getOrFail()->setting("messaging.templates.{$event}", []);

        return array_filter($saved, fn ($v) => $v !== null && $v !== '') + self::defaults()[$event];
    }

    private function isOn(string $event): bool
    {
        return $this->current->get() !== null && (bool) $this->template($event)['enabled']
            && MessagingChannel::query()->where('is_active', true)->exists();
    }

    /** Half an hour either side, like the tracking page. */
    private function window(Carbon $eta, Tenant $tenant): string
    {
        $eta = $eta->copy()->timezone($tenant->timezone);

        return $eta->copy()->subMinutes(30)->format('H:i').'–'.$eta->copy()->addMinutes(30)->format('H:i');
    }
}
