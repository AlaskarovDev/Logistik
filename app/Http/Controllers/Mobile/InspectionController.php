<?php

namespace App\Http\Controllers\Mobile;

use App\Enums\TripStatus;
use App\Http\Controllers\Controller;
use App\Models\Driver;
use App\Models\Trip;
use App\Models\Vehicle;
use App\Services\Fleet\FleetService;
use App\Support\ClientTime;
use App\Support\Modules;
use App\Support\Tenancy\CurrentTenant;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;

/** Driver-side fleet endpoints: vehicle inspections (DVIR) and fuel fills. */
class InspectionController extends Controller
{
    public function __construct(private FleetService $fleet, private CurrentTenant $current)
    {
    }

    public function checklist(Request $request): JsonResponse
    {
        if ($denied = $this->moduleGate()) {
            return $denied;
        }

        $vehicle = $this->resolveVehicle($request, $request->integer('vehicle_id') ?: null, $request->integer('trip_id') ?: null);

        return response()->json(['data' => [
            'vehicle' => $vehicle ? ['id' => $vehicle->id, 'plate' => $vehicle->plate, 'odometer_km' => $vehicle->odometer_km] : null,
            'items' => $this->fleet->checklist($vehicle, $this->current->getOrFail()->setting('fleet.checklist')),
        ]]);
    }

    public function store(Request $request): JsonResponse
    {
        if ($denied = $this->moduleGate()) {
            return $denied;
        }

        $request->validate([
            'payload' => ['required', 'json'],
            'photos' => ['nullable', 'array', 'max:5'],
            'photos.*' => ['image', 'mimes:jpg,jpeg,png,webp', 'max:6144'],
        ]);
        $data = validator(json_decode($request->input('payload'), true) ?? [], [
            'client_uuid' => ['required', 'uuid'],
            'vehicle_id' => ['nullable', 'integer'],
            'trip_id' => ['nullable', 'integer'],
            'type' => ['required', 'in:pre_trip,post_trip'],
            'odometer_km' => ['nullable', 'integer', 'min:0'],
            'checklist' => ['required', 'array', 'min:1', 'max:50'],
            'checklist.*.key' => ['required', 'string', 'max:60'],
            'checklist.*.label' => ['nullable', 'string', 'max:120'],
            'checklist.*.ok' => ['required', 'boolean'],
            'checklist.*.note' => ['nullable', 'string', 'max:500'],
        ])->validate();

        $vehicle = $this->resolveVehicle($request, $data['vehicle_id'] ?? null, $data['trip_id'] ?? null);
        if ($vehicle === null) {
            return $this->error(422, 'vehicle_required', __('Maşın müəyyən edilmədi.'));
        }

        $labels = collect($this->fleet->checklist($vehicle, $this->current->getOrFail()->setting('fleet.checklist')))->pluck('label', 'key');
        $data['checklist'] = array_map(fn ($i) => $i + ['label' => $labels[$i['key']] ?? $i['key']], $data['checklist']);

        // Replay of the same action: return it without storing anything again.
        $existing = \App\Models\VehicleInspection::query()->where('client_uuid', $data['client_uuid'])->first();
        if ($existing !== null && $existing->driver_id !== $this->driver($request)->id) {
            return $this->error(409, 'duplicate_uuid', __('Bu əməliyyat ID-si artıq istifadə olunub.'));
        }

        $paths = $existing ? [] : array_values(array_map(fn (UploadedFile $f) => Storage::disk('local')->putFileAs(
            'inspections/'.$this->current->id().'/'.now()->format('Y/m/d'),
            $f,
            \Illuminate\Support\Str::random(40).'.'.strtolower($f->guessExtension() ?: 'jpg'),
        ), $request->file('photos', [])));

        $inspection = $this->fleet->recordInspection($data + [
            'vehicle_id' => $vehicle->id,
            'driver_id' => $this->driver($request)->id,
        ], $paths);

        return response()->json(['data' => [
            'id' => $inspection->id,
            'status' => $inspection->status,
            'has_defects' => $inspection->has_defects,
            'work_order_id' => $inspection->work_order_id,
        ]]);
    }

    public function fuel(Request $request): JsonResponse
    {
        if ($denied = $this->moduleGate()) {
            return $denied;
        }

        $data = $request->validate([
            'client_uuid' => ['required', 'uuid'],
            'vehicle_id' => ['nullable', 'integer'],
            'liters' => ['required', 'numeric', 'gt:0', 'max:2000'],
            'amount' => ['nullable', 'numeric', 'min:0'],
            'odometer_km' => ['nullable', 'integer', 'min:0'],
            'full_tank' => ['nullable', 'boolean'],
            'station' => ['nullable', 'string', 'max:120'],
            'payment_method' => ['nullable', 'in:cash,card,fuel_card'],
            'filled_at' => ['nullable', 'date', 'before_or_equal:+5 minutes'],
        ]);

        $vehicle = $this->resolveVehicle($request, $data['vehicle_id'] ?? null, null);
        if ($vehicle === null) {
            return $this->error(422, 'vehicle_required', __('Maşın müəyyən edilmədi.'));
        }

        $log = $this->fleet->recordFuel([
            'client_uuid' => $data['client_uuid'],
            'vehicle_id' => $vehicle->id,
            'driver_id' => $this->driver($request)->id,
            'filled_at' => ClientTime::parse($data['filled_at'] ?? null) ?? now(),
            'liters' => $data['liters'],
            'amount' => $data['amount'] ?? 0,
            'odometer_km' => $data['odometer_km'] ?? null,
            'full_tank' => $data['full_tank'] ?? true,
            'station' => $data['station'] ?? null,
            'payment_method' => $data['payment_method'] ?? null,
        ]);

        return response()->json(['data' => ['id' => $log->id, 'price_per_liter' => $log->price_per_liter]]);
    }

    private function driver(Request $request): Driver
    {
        return $request->attributes->get('driver');
    }

    /** Explicit vehicle, else the vehicle of the trip, the active trip, or the driver's default vehicle. */
    private function resolveVehicle(Request $request, ?int $vehicleId, ?int $tripId): ?Vehicle
    {
        $driver = $this->driver($request);

        if ($vehicleId) {
            return Vehicle::query()->where('is_active', true)->find($vehicleId);
        }

        $trip = $tripId
            ? Trip::query()->where('driver_id', $driver->id)->find($tripId)
            : Trip::query()->where('driver_id', $driver->id)
                ->whereIn('status', [TripStatus::InProgress->value, TripStatus::Ready->value])
                ->orderByDesc('planned_date')->orderByDesc('id')->first();

        $id = $trip?->vehicle_id ?? $driver->default_vehicle_id;

        return $id ? Vehicle::query()->find($id) : null;
    }

    private function moduleGate(): ?JsonResponse
    {
        return $this->current->getOrFail()->hasModule(Modules::FLEET)
            ? null
            : $this->error(403, 'module_disabled', __('Avtopark modulu aktiv deyil.'));
    }

    private function error(int $status, string $code, string $message): JsonResponse
    {
        return response()->json(['error' => ['code' => $code, 'message' => $message]], $status);
    }
}
