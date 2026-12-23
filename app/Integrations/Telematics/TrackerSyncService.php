<?php

namespace App\Integrations\Telematics;

use App\Models\TrackerConnection;
use App\Models\Vehicle;
use App\Services\Telematics\TelemetryService;
use Throwable;

class TrackerSyncService
{
    public function __construct(private TelemetryService $telemetry)
    {
    }

    /** @return array{units: int, stored: int, unknown: list<string>} */
    public function sync(TrackerConnection $connection): array
    {
        try {
            $units = (new WialonClient($connection))->units();
            // A unit is found by its IMEI, Wialon id or name: use the one a vehicle card carries.
            $known = Vehicle::query()->where('is_active', true)->whereNotNull('gps_tracker_id')->pluck('gps_tracker_id')->flip();
            $result = $this->telemetry->record(array_map(
                fn (array $u) => ['tracker_id' => collect($u['ids'])->first(fn (string $id) => $known->has($id)) ?? $u['name']] + $u,
                $units,
            ));
            $connection->forceFill(['last_sync_at' => now(), 'last_status' => $result['unknown'] === [] ? 'ok' : 'partial',
                'last_error' => $result['unknown'] === [] ? null : mb_substr(__('Maşın kartında tapılmadı: :u', ['u' => implode(', ', $result['unknown'])]), 0, 1000)])->saveQuietly();

            return ['units' => count($units)] + $result;
        } catch (Throwable $e) {
            $connection->forceFill(['last_sync_at' => now(), 'last_status' => 'error', 'last_error' => mb_substr($e->getMessage(), 0, 1000)])->saveQuietly();

            throw $e;
        }
    }
}
