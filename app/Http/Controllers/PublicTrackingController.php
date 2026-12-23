<?php

namespace App\Http\Controllers;

use App\Enums\StopStatus;
use App\Enums\TripStatus;
use App\Models\Tenant;
use App\Models\TripStop;
use App\Support\Tenancy\CurrentTenant;
use App\Support\Tenancy\TenantScope;
use Illuminate\Http\Response;

/**
 * Public delivery tracking for the end customer (link sent by SMS / shown on
 * the waybill). Shows only what the receiver needs: no address, phone or
 * other customers' stops. While the delivery is on its way the map shows the
 * destination and the courier's last known position (if recent).
 */
class PublicTrackingController extends Controller
{
    /** The courier's position is shown if it is at most this old. */
    private const LIVE_MAX_AGE_MIN = 60;

    public function __invoke(string $token, CurrentTenant $current): Response
    {
        abort_unless(preg_match('/^[A-Za-z0-9]{20,64}$/', $token) === 1, 404);

        $stop = TripStop::query()->withoutGlobalScope(TenantScope::class)->where('tracking_token', $token)->first();
        abort_if($stop === null, 404);

        $tenant = Tenant::query()->find($stop->tenant_id);
        abort_if($tenant === null || ! $tenant->isLicenseValid(), 404);

        $data = $current->runAs($tenant, function () use ($stop, $tenant) {
            $stop->load(['trip.driver', 'trip.vehicle', 'customer', 'orders']);
            $trip = $stop->trip;

            if ($trip->planned_date->copy()->addDays(2)->endOfDay()->isPast()) {
                return ['expired' => true, 'company' => $tenant->name];
            }

            $inProgress = $trip->status === TripStatus::InProgress;
            $pendingBefore = $inProgress
                ? TripStop::query()->where('trip_id', $trip->id)->where('sequence', '<', $stop->sequence)
                    ->whereIn('status', [StopStatus::Pending->value, StopStatus::Arrived->value, StopStatus::Skipped->value])->count()
                : null;
            $eta = $stop->eta_at ?? $stop->planned_arrival_at;
            $driver = $trip->driver;
            $onTheWay = $inProgress && ! $stop->status->isDone();
            $position = $onTheWay ? $trip->livePosition() : null;
            $showLive = $position !== null && $position['seen_at']->gt(now()->subMinutes(self::LIVE_MAX_AGE_MIN));

            return [
                'expired' => false,
                'company' => $tenant->name,
                'customer' => $stop->customer?->name,
                'orders' => $stop->orders->pluck('number')->all(),
                'stop_status' => $stop->status,
                'trip_status' => $trip->status,
                'pending_before' => $pendingBefore,
                'eta_from' => $eta?->copy()->subMinutes(30)->timezone($tenant->timezone)->format('H:i'),
                'eta_to' => $eta?->copy()->addMinutes(30)->timezone($tenant->timezone)->format('H:i'),
                'date' => $trip->planned_date->format('d.m.Y'),
                'completed_at' => $stop->completed_at?->timezone($tenant->timezone)->format('d.m.Y H:i'),
                'driver' => $driver ? strtok(trim($driver->name), ' ') : null,
                'plate' => $trip->vehicle ? $this->maskPlate($trip->vehicle->plate) : null,
                'live' => $showLive ? [
                    'lat' => $position['lat'],
                    'lng' => $position['lng'],
                    'age_min' => max(0, (int) $position['seen_at']->diffInMinutes(now())),
                ] : null,
                'destination' => $onTheWay && $stop->lat ? ['lat' => $stop->lat, 'lng' => $stop->lng] : null,
            ];
        });

        return response()
            ->view('public.track', $data)
            ->header('Referrer-Policy', 'no-referrer')
            ->header('X-Robots-Tag', 'noindex, nofollow')
            ->header('Cache-Control', 'no-store');
    }

    private function maskPlate(string $plate): string
    {
        $chars = preg_replace('/\s+/', '', $plate);
        $visible = mb_substr($chars, -3);

        return str_repeat('•', max(0, mb_strlen($chars) - 3)).$visible;
    }
}
