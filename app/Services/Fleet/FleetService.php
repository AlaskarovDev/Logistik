<?php

namespace App\Services\Fleet;

use App\Models\Driver;
use App\Models\FuelLog;
use App\Models\MaintenanceSchedule;
use App\Models\Vehicle;
use App\Models\VehicleDocument;
use App\Models\VehicleInspection;
use App\Models\WorkOrder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class FleetService
{
    /**
     * Fuel consumption with the full-tank method: litres filled after the
     * first full tank up to and including the last full tank, divided by
     * the distance between those two full tanks.
     *
     * @return array{liters: float, distance_km: int, l100: float|null, norm: float|null, deviation_pct: float|null, amount: float, cost_per_km: float|null}
     */
    public function consumption(Vehicle $vehicle, Carbon $from, Carbon $to): array
    {
        $logs = FuelLog::query()->where('vehicle_id', $vehicle->id)
            ->whereBetween('filled_at', [$from, $to])
            ->whereNotNull('odometer_km')
            ->orderBy('filled_at')->orderBy('id')
            ->get();

        $amount = round($logs->sum('amount'), 2);
        $fulls = $logs->filter(fn (FuelLog $l) => $l->full_tank)->values();

        $liters = 0.0;
        $distance = 0;
        if ($fulls->count() >= 2) {
            $first = $fulls->first();
            $last = $fulls->last();
            $distance = max(0, $last->odometer_km - $first->odometer_km);
            $liters = (float) $logs->filter(fn (FuelLog $l) => $l->filled_at->gt($first->filled_at) || ($l->filled_at->eq($first->filled_at) && $l->id > $first->id))
                ->filter(fn (FuelLog $l) => $l->filled_at->lt($last->filled_at) || ($l->filled_at->eq($last->filled_at) && $l->id <= $last->id))
                ->sum('liters');
        }

        $l100 = $distance > 0 ? round($liters / $distance * 100, 2) : null;
        $norm = $vehicle->fuel_norm_l100 ?: null;

        return [
            'liters' => round($liters, 2),
            'distance_km' => $distance,
            'l100' => $l100,
            'norm' => $norm,
            'deviation_pct' => $l100 !== null && $norm ? round(($l100 - $norm) / $norm * 100, 1) : null,
            'amount' => $amount,
            'cost_per_km' => $distance > 0 ? round($amount / $distance, 3) : null,
        ];
    }

    /** @return Collection<int, array{vehicle: Vehicle, stats: array}> */
    public function consumptionReport(Carbon $from, Carbon $to): Collection
    {
        return Vehicle::query()->where('is_active', true)->orderBy('plate')->get()
            ->map(fn (Vehicle $v) => ['vehicle' => $v, 'stats' => $this->consumption($v, $from, $to)]);
    }

    /**
     * Documents, vehicle dates and driver licences expiring within $days
     * (including already expired ones).
     *
     * @return Collection<int, array{subject: string, type: string, expires_at: Carbon, days_left: int}>
     */
    public function expiringDocuments(int $days = 30): Collection
    {
        $limit = today()->addDays($days);
        $items = collect();

        VehicleDocument::query()->with('vehicle')->whereNotNull('expires_at')->whereDate('expires_at', '<=', $limit)
            ->orderBy('expires_at')->orderBy('id')->get()
            ->each(fn (VehicleDocument $d) => $items->push($this->expiry($d->vehicle?->plate ?? '—', __(VehicleDocument::TYPES[$d->type] ?? $d->type), $d->expires_at)));

        Vehicle::query()->where('is_active', true)->orderBy('id')->get()->each(function (Vehicle $v) use ($limit, $items) {
            if ($v->insurance_expires_at && $v->insurance_expires_at->lte($limit)) {
                $items->push($this->expiry($v->plate, __('Sığorta'), $v->insurance_expires_at));
            }
            if ($v->inspection_expires_at && $v->inspection_expires_at->lte($limit)) {
                $items->push($this->expiry($v->plate, __('Texniki baxış'), $v->inspection_expires_at));
            }
        });

        Driver::query()->where('is_active', true)->whereNotNull('license_expires_at')->whereDate('license_expires_at', '<=', $limit)
            ->orderBy('id')->get()
            ->each(fn (Driver $d) => $items->push($this->expiry($d->name, __('Sürücülük vəsiqəsi'), $d->license_expires_at)));

        return $items->sortBy('expires_at')->values();
    }

    /** @return Collection<int, MaintenanceSchedule> */
    public function dueMaintenance(): Collection
    {
        return MaintenanceSchedule::query()->with('vehicle')->where('is_active', true)->orderBy('id')->get()
            ->filter(fn (MaintenanceSchedule $s) => $s->isDue((int) ($s->vehicle?->odometer_km ?? 0)))
            ->values();
    }

    public function updateOdometer(?Vehicle $vehicle, ?int $km): void
    {
        if ($vehicle && $km !== null && $km > (int) $vehicle->odometer_km) {
            $vehicle->forceFill(['odometer_km' => $km])->saveQuietly();
        }
    }

    public function startWorkOrder(WorkOrder $order): WorkOrder
    {
        if ($order->status === 'planned') {
            $order->update(['status' => 'in_progress']);
        }

        return $order;
    }

    public function completeWorkOrder(WorkOrder $order, ?int $odometerKm, ?float $cost, ?string $vendor = null): WorkOrder
    {
        return DB::transaction(function () use ($order, $odometerKm, $cost, $vendor) {
            $order->update([
                'status' => 'done',
                'completed_at' => now(),
                'odometer_km' => $odometerKm ?? $order->odometer_km,
                'cost' => $cost ?? $order->cost,
                'vendor' => $vendor ?? $order->vendor,
            ]);

            if ($schedule = $order->schedule) {
                $schedule->update(['last_done_at' => today(), 'last_done_km' => $order->odometer_km ?? $schedule->last_done_km]);
            }

            $this->updateOdometer($order->vehicle, $order->odometer_km);

            // A repair raised by an inspection defect resolves the inspection.
            VehicleInspection::query()->where('work_order_id', $order->id)->where('status', 'defect')
                ->update(['status' => 'resolved', 'resolved_at' => now(), 'resolution_note' => __('İş sifarişi tamamlandı')]);

            return $order;
        });
    }

    /**
     * Record a pre/post-trip inspection (idempotent on client_uuid). A defect
     * opens a planned repair work order.
     *
     * @param  array{client_uuid: string, vehicle_id: int, driver_id?: int|null, trip_id?: int|null, type: string, odometer_km?: int|null, checklist: list<array{key: string, label?: string, ok: bool, note?: string|null}>}  $data
     * @param  list<string>  $photoPaths
     */
    public function recordInspection(array $data, array $photoPaths = []): VehicleInspection
    {
        if ($existing = VehicleInspection::query()->where('client_uuid', $data['client_uuid'])->first()) {
            return $existing;
        }

        return DB::transaction(function () use ($data, $photoPaths) {
            $defects = collect($data['checklist'])->reject(fn ($i) => (bool) $i['ok']);
            $vehicle = Vehicle::query()->findOrFail($data['vehicle_id']);

            $inspection = VehicleInspection::query()->create([
                'client_uuid' => $data['client_uuid'],
                'vehicle_id' => $vehicle->id,
                'driver_id' => $data['driver_id'] ?? null,
                'trip_id' => $data['trip_id'] ?? null,
                'type' => $data['type'],
                'odometer_km' => $data['odometer_km'] ?? null,
                'checklist' => array_values($data['checklist']),
                'has_defects' => $defects->isNotEmpty(),
                'status' => $defects->isNotEmpty() ? 'defect' : 'ok',
                'photo_paths' => $photoPaths,
            ]);

            if ($defects->isNotEmpty()) {
                $order = WorkOrder::query()->create([
                    'vehicle_id' => $vehicle->id,
                    'type' => 'repair',
                    'status' => 'planned',
                    'title' => __('Baxış qüsuru: :plate', ['plate' => $vehicle->plate]),
                    'description' => $defects->map(fn ($i) => '• '.($i['label'] ?? $i['key']).(empty($i['note']) ? '' : ': '.$i['note']))->implode("\n"),
                    'odometer_km' => $data['odometer_km'] ?? null,
                ]);
                $inspection->forceFill(['work_order_id' => $order->id])->save();
            }

            $this->updateOdometer($vehicle, $data['odometer_km'] ?? null);

            return $inspection;
        });
    }

    /** @param  array{client_uuid?: string|null, vehicle_id: int, driver_id?: int|null}  $data */
    public function recordFuel(array $data): FuelLog
    {
        if (! empty($data['client_uuid']) && ($existing = FuelLog::query()->where('client_uuid', $data['client_uuid'])->first())) {
            return $existing;
        }

        $log = FuelLog::query()->create($data);
        $this->updateOdometer($log->vehicle, $log->odometer_km);

        return $log;
    }

    /** @return list<array{key: string, label: string}> */
    public function checklist(?Vehicle $vehicle, ?array $custom = null): array
    {
        $items = $custom ?: [
            ['key' => 'tires', 'label' => __('Təkərlər və təzyiq')],
            ['key' => 'brakes', 'label' => __('Əyləc sistemi')],
            ['key' => 'lights', 'label' => __('İşıqlar və siqnallar')],
            ['key' => 'mirrors', 'label' => __('Güzgülər və şüşələr')],
            ['key' => 'fluids', 'label' => __('Maye səviyyələri (yağ, antifriz)')],
            ['key' => 'cargo', 'label' => __('Yük bölməsi və qapılar')],
            ['key' => 'fridge', 'label' => __('Soyuducu qurğu')],
            ['key' => 'documents', 'label' => __('Sənədlər (texpasport, sığorta)')],
            ['key' => 'cleanliness', 'label' => __('Təmizlik')],
            ['key' => 'fuel', 'label' => __('Yanacaq səviyyəsi')],
        ];

        return array_values(array_filter(array_map(fn ($i) => [
            'key' => (string) ($i['key'] ?? Str::slug($i['label'] ?? '')),
            'label' => (string) ($i['label'] ?? $i['key']),
        ], $items), fn ($i) => $i['key'] !== 'fridge' || $vehicle?->is_refrigerated));
    }

    private function expiry(string $subject, string $type, Carbon $date): array
    {
        return ['subject' => $subject, 'type' => $type, 'expires_at' => $date, 'days_left' => (int) today()->diffInDays($date, false)];
    }
}
