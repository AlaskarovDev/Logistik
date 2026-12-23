<?php

namespace App\Services\Telematics;

use App\Enums\TripStatus;
use App\Models\Trip;
use App\Models\User;
use App\Models\Vehicle;
use App\Models\VehiclePosition;
use App\Services\Webhooks\WebhookDispatcher;
use App\Support\Geo\Geo;
use App\Support\Tenancy\CurrentTenant;
use Filament\Notifications\Notification;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Gate;

/** Stores what GPS devices report and watches the cargo temperature. */
class TelemetryService
{
    public function __construct(private CurrentTenant $current, private WebhookDispatcher $webhooks)
    {
    }

    /**
     * @param  iterable<array{tracker_id: string, lat: float|null, lng: float|null, speed_kmh?: float|null, heading?: int|null, temperature_c?: float|null, recorded_at: Carbon}>  $points
     * @return array{stored: int, unknown: list<string>}
     */
    public function record(iterable $points): array
    {
        $points = collect($points);
        $vehicles = $this->vehicles($points->pluck('tracker_id'));
        $stored = 0;

        foreach ($points->groupBy(fn (array $p) => self::key($p['tracker_id'])) as $key => $group) {
            if ($vehicle = $vehicles->get($key)) {
                $stored += $this->recordFor($vehicle, $group);
            }
        }

        return [
            'stored' => $stored,
            'unknown' => $points->pluck('tracker_id')->unique()->reject(fn ($id) => $vehicles->has(self::key($id)))->values()->all(),
        ];
    }

    private function recordFor(Vehicle $vehicle, Collection $points): int
    {
        // A device with a wrong clock must not freeze the last position in the future.
        $points = $points->filter(fn (array $p) => $p['recorded_at']->lte(now()->addMinutes(5)) && $p['recorded_at']->gt(now()->subDays(30)))
            ->sortBy(fn (array $p) => $p['recorded_at']->getTimestamp())->values();
        $located = $points->filter(fn (array $p) => Geo::isValidPoint($p['lat'] ?? null, $p['lng'] ?? null))->values();
        $tripId = Trip::query()->where('vehicle_id', $vehicle->id)->where('status', TripStatus::InProgress->value)->value('id');

        $stored = 0;
        foreach ($located->chunk(200) as $chunk) {
            $stored += VehiclePosition::query()->insertOrIgnore($chunk->map(fn (array $p) => [
                'tenant_id' => $vehicle->tenant_id,
                'vehicle_id' => $vehicle->id,
                'trip_id' => $tripId,
                'lat' => $p['lat'],
                'lng' => $p['lng'],
                'speed_kmh' => isset($p['speed_kmh']) ? min(999, max(0, round($p['speed_kmh'], 1))) : null,
                'heading' => isset($p['heading']) ? ((int) $p['heading'] % 360 + 360) % 360 : null,
                'temp_c' => $this->temperature($p),
                'recorded_at' => $p['recorded_at'],
                'created_at' => now(),
            ])->all());
        }

        $last = $located->last();
        if ($last !== null && ($vehicle->last_seen_at === null || $last['recorded_at']->gt($vehicle->last_seen_at))) {
            $vehicle->forceFill([
                'last_lat' => $last['lat'], 'last_lng' => $last['lng'],
                'last_speed_kmh' => isset($last['speed_kmh']) ? min(999, max(0, round($last['speed_kmh'], 1))) : null,
                'last_seen_at' => $last['recorded_at'],
            ]);
        }
        foreach ($points as $point) {
            $this->watchTemperature($vehicle, $this->temperature($point), $point['recorded_at']);
        }
        $vehicle->saveQuietly();

        return $stored;
    }

    /** One alert per breach, once the cargo has been outside the limits long enough (doors open at every stop). */
    private function watchTemperature(Vehicle $vehicle, ?float $temp, Carbon $at): void
    {
        if ($temp === null || ($vehicle->last_temp_at !== null && $at->lte($vehicle->last_temp_at))) {
            return;
        }
        $vehicle->forceFill(['last_temp_c' => $temp, 'last_temp_at' => $at]);

        if (! $vehicle->temperatureOutOfRange()) {
            $vehicle->forceFill(['temp_breach_since' => null, 'temp_alerted_at' => null]);

            return;
        }
        $vehicle->temp_breach_since ??= $at;
        $minutes = (int) $this->current->getOrFail()->setting('fleet.temp_alert_minutes', 10);
        if ($vehicle->temp_alerted_at === null && $vehicle->temp_breach_since->lte($at->copy()->subMinutes($minutes))) {
            $vehicle->temp_alerted_at = now();
            $this->alert($vehicle, $temp, $at);
        }
    }

    private function alert(Vehicle $vehicle, float $temp, Carbon $at): void
    {
        $tenant = $this->current->getOrFail();
        $trip = Trip::query()->with('driver')->where('vehicle_id', $vehicle->id)->where('status', TripStatus::InProgress->value)->first();
        $limits = ($vehicle->temp_min_c ?? '…').' … '.($vehicle->temp_max_c ?? '…');

        $users = User::query()->ofTenant($tenant->id)->where('is_active', true)->get()
            ->filter(fn (User $u) => Gate::forUser($u)->allows('tracking.view'));
        if ($users->isNotEmpty()) {
            Notification::make()->danger()
                ->title(__(':plate — temperatur həddən kənardır: :t °C', ['plate' => $vehicle->plate, 't' => $temp]))
                ->body(trim(__('İcazə verilən: :l °C. :from-dan bəri.', ['l' => $limits, 'from' => $vehicle->temp_breach_since->copy()->timezone($tenant->timezone)->format('H:i')])
                    ."\n".($trip ? __('Reys :n', ['n' => $trip->number]).' · '.($trip->driver?->name ?? '').' '.($trip->driver?->phone ?? '') : '')))
                ->sendToDatabase($users);
        }

        $this->webhooks->dispatch('vehicle.temperature', [
            'plate' => $vehicle->plate, 'temperature_c' => $temp, 'min_c' => $vehicle->temp_min_c, 'max_c' => $vehicle->temp_max_c,
            'since' => $vehicle->temp_breach_since->toIso8601String(), 'recorded_at' => $at->toIso8601String(), 'trip_number' => $trip?->number,
        ]);
    }

    private function temperature(array $point): ?float
    {
        $t = $point['temperature_c'] ?? null;

        // Disconnected sensors report values like -273 or 850.
        return is_numeric($t) && $t > -90 && $t < 120 ? round((float) $t, 1) : null;
    }

    /** @return Collection<string, Vehicle> by tracker id, else by plate */
    private function vehicles(Collection $ids): Collection
    {
        $wanted = $ids->map(fn ($id) => self::key($id))->unique()->flip();
        $vehicles = Vehicle::query()->where('is_active', true)->orderBy('id')->get()->toBase();
        $byPlate = $vehicles->keyBy(fn (Vehicle $v) => self::key($v->plate));
        $byTracker = $vehicles->filter(fn (Vehicle $v) => filled($v->gps_tracker_id))->keyBy(fn (Vehicle $v) => self::key($v->gps_tracker_id));

        return $byPlate->merge($byTracker)->intersectByKeys($wanted);
    }

    /** "10-AB-123", "10 ab 123" and "10AB123" are the same vehicle. */
    private static function key(mixed $id): string
    {
        return 'k'.mb_strtoupper(preg_replace('/[\s\-_.]+/u', '', (string) $id));
    }
}
