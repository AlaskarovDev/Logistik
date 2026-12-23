<?php

namespace App\Http\Controllers\Api\V1;

use App\Services\Telematics\TelemetryService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;

/**
 * Vehicle positions pushed by a GPS server. Vehicles are matched by the
 * "GPS tracker ID" of the vehicle card, else by plate.
 */
class TelemetryController extends ApiController
{
    /**
     * Send positions and cargo temperature.
     *
     * Accepts up to 500 `points`, or one position as Traccar forwards it
     * (`forward.type=json`). Points sent twice are stored once.
     */
    public function store(Request $request, TelemetryService $telemetry): JsonResponse
    {
        $traccar = $request->has('position') && $request->has('device');
        $data = $traccar ? ['points' => [$this->fromTraccar($request)]] : $request->all();

        $data = validator($data, [
            'points' => ['required', 'array', 'min:1', 'max:500'],
            'points.*.tracker_id' => ['required', 'string', 'max:60'],
            'points.*.lat' => ['nullable', 'numeric', 'between:-90,90', 'required_without:points.*.temperature_c'],
            'points.*.lng' => ['nullable', 'numeric', 'between:-180,180', 'required_with:points.*.lat'],
            'points.*.speed_kmh' => ['nullable', 'numeric', 'min:0'],
            'points.*.heading' => ['nullable', 'numeric', 'between:0,360'],
            'points.*.temperature_c' => ['nullable', 'numeric'],
            'points.*.recorded_at' => ['required', 'date'],
        ])->validate();

        return response()->json(['data' => $telemetry->record(array_map(fn (array $p) => [
            ...$p,
            'recorded_at' => Carbon::parse($p['recorded_at'])->timezone(config('app.timezone')),
        ], $data['points']))]);
    }

    /** @return array<string, mixed> */
    private function fromTraccar(Request $request): array
    {
        $position = (array) $request->input('position');
        $attributes = (array) ($position['attributes'] ?? []);
        $speed = $position['speed'] ?? null;

        return [
            'tracker_id' => (string) $request->input('device.uniqueId'),
            'lat' => $position['latitude'] ?? null,
            'lng' => $position['longitude'] ?? null,
            'speed_kmh' => is_numeric($speed) ? round($speed * 1.852, 1) : null, // knots
            'heading' => $position['course'] ?? null,
            'temperature_c' => $attributes['temp1'] ?? $attributes['bleTemp1'] ?? null,
            'recorded_at' => $position['fixTime'] ?? $position['deviceTime'] ?? null,
        ];
    }
}
