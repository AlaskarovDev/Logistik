<?php

namespace App\Services\Push;

use App\Enums\TripStatus;
use App\Jobs\SendPush;
use App\Models\Driver;
use App\Models\Trip;

/** Tells drivers when a dispatched trip is given to them or taken away. */
class TripPushNotifier
{
    public function __construct(private FcmClient $fcm)
    {
    }

    /** Call from the model's "updated" event, while the original values are still known. */
    public function tripUpdated(Trip $trip): void
    {
        if (! $trip->wasChanged(['status', 'driver_id']) || ! $this->fcm->isConfigured()) {
            return;
        }

        $before = $trip->getOriginal('status') === TripStatus::Ready ? $trip->getOriginal('driver_id') : null;
        $after = $trip->status === TripStatus::Ready ? $trip->driver_id : null;
        if ($before === $after) {
            return;
        }

        if ($after !== null) {
            $this->notify($after, $trip, 'trip_assigned', __('Yeni reys: :n', ['n' => $trip->number]),
                __('Tarix: :d, dayanacaq: :s', ['d' => $trip->planned_date->format('d.m.Y'), 's' => $trip->stops()->count()]));
        }
        // Ready → in progress is the driver's own action, not a withdrawal.
        if ($before !== null && $trip->status !== TripStatus::InProgress) {
            $this->notify($before, $trip, 'trip_withdrawn', __('Reys geri götürüldü: :n', ['n' => $trip->number]),
                __('Bu reys artıq sizə təyin olunmayıb.'));
        }
    }

    private function notify(int $driverId, Trip $trip, string $type, string $title, string $body): void
    {
        $userId = Driver::query()->whereKey($driverId)->where('is_active', true)->value('user_id');
        if ($userId !== null) {
            SendPush::dispatch($trip->tenant_id, $userId, $title, $body, [
                'type' => $type,
                'trip_id' => (string) $trip->id,
                'date' => $trip->planned_date->toDateString(),
            ])->afterCommit();
        }
    }
}
