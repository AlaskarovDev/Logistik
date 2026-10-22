<?php

namespace App\Filament\App\Pages;

use App\Filament\App\Resources\Zones\ZoneResource;
use App\Models\Driver;
use App\Models\Vehicle;
use App\Models\Warehouse;
use App\Models\Zone;
use BackedEnum;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Livewire\Attributes\Renderless;
use UnitEnum;

/**
 * Zone division wizard (legacy "Zona bölgüsü"): pick a city on the
 * administrative map of Azerbaijan, build the zone from rayons / settlements
 * or draw it freehand, then assign drivers and vehicles. Client side:
 * public/js/qsl-zone-wizard.js.
 */
class ZoneDivision extends Page
{
    protected string $view = 'filament.app.pages.zone-division';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedMapPin;

    protected static string|UnitEnum|null $navigationGroup = 'Əməliyyatlar';

    protected static ?int $navigationSort = 49;

    protected static ?string $slug = 'zone-division';

    /** Hard limits for stored geometry (legacy portal used the same). */
    private const MAX_POINTS = 60000;

    public static function getNavigationLabel(): string
    {
        return __('Zona bölgüsü');
    }

    public function getTitle(): string
    {
        return __('Zona bölgüsü');
    }

    public function getSubheading(): ?string
    {
        return __('Azərbaycanın siyasi-inzibati xəritəsindən şəhər seçin');
    }

    public static function canAccess(): bool
    {
        return Gate::allows('zones.view');
    }

    public function bootData(): array
    {
        return [
            'canEdit' => Gate::allows('zones.create') || Gate::allows('zones.update'),
            'canDelete' => Gate::allows('zones.delete'),
            'geoUrl' => asset('vendor/geo/az-districts.geojson'),
            'clippingUrl' => asset('vendor/polygon-clipping/polygon-clipping.umd.js'),
            'unitsUrl' => url('geo/city/__ID__/units'),
            'zones' => $this->zones(),
            'drivers' => Driver::query()->where('is_active', true)->orderBy('name')->get(['id', 'code', 'name', 'phone'])->all(),
            'vehicles' => Vehicle::query()->where('is_active', true)->orderBy('plate')->get(['id', 'plate', 'name', 'type', 'capacity_kg'])
                ->map(fn (Vehicle $v) => ['id' => $v->id, 'plate' => $v->plate, 'name' => $v->name, 'type' => $v->type->value, 'kg' => (float) $v->capacity_kg])->all(),
            'warehouses' => Warehouse::query()->where('is_active', true)->orderBy('name')->get(['id', 'name'])->all(),
            'days' => ZoneResource::DAYS,
        ];
    }

    private function zones(): array
    {
        return Zone::query()->with(['drivers:id', 'vehicles:id'])->withCount('customers')->orderBy('name')->get()
            ->map(fn (Zone $z) => [
                'id' => $z->id, 'code' => $z->code, 'name' => $z->name, 'color' => $z->color,
                'city_osm_id' => $z->city_osm_id ? (int) $z->city_osm_id : null, 'city_name' => $z->city_name,
                'mode' => $z->mode, 'polygon' => $z->polygon, 'units' => $z->units ?? [],
                'delivery_days' => array_map('intval', $z->delivery_days ?? []), 'warehouse_id' => $z->warehouse_id,
                'is_active' => $z->is_active, 'note' => $z->note, 'customers' => $z->customers_count,
                'driver_ids' => $z->drivers->pluck('id')->all(), 'vehicle_ids' => $z->vehicles->pluck('id')->all(),
            ])->all();
    }

    /** Create or update a zone; returns the fresh zone list or null on error. */
    #[Renderless]
    public function saveZone(array $data): ?array
    {
        $existing = ! empty($data['id']) ? Zone::query()->find((int) $data['id']) : null;
        abort_unless(Gate::allows($existing ? 'zones.update' : 'zones.create'), 403);

        $validator = Validator::make($data, [
            'name' => ['required', 'string', 'max:120'],
            'code' => ['nullable', 'string', 'max:50'],
            'color' => ['required', 'regex:/^#[0-9a-fA-F]{6}$/'],
            'city_osm_id' => ['nullable', 'integer'],
            'city_name' => ['nullable', 'string', 'max:120'],
            'mode' => ['required', 'in:units,draw'],
            'polygon' => ['required', 'array'],
            'polygon.type' => ['required', 'in:Polygon,MultiPolygon'],
            'polygon.coordinates' => ['required', 'array', 'min:1'],
            'units' => ['nullable', 'array', 'max:500'],
            'units.*.osm_id' => ['required', 'integer'],
            'units.*.osm_type' => ['required', 'in:way,relation'],
            'units.*.name' => ['required', 'string', 'max:200'],
            'units.*.kind' => ['nullable', 'string', 'max:20'],
            'delivery_days' => ['nullable', 'array'],
            'delivery_days.*' => ['integer', 'between:1,7'],
            'warehouse_id' => ['nullable', 'integer'],
            'driver_ids' => ['nullable', 'array'],
            'driver_ids.*' => ['integer'],
            'vehicle_ids' => ['nullable', 'array'],
            'vehicle_ids.*' => ['integer'],
            'note' => ['nullable', 'string', 'max:500'],
        ]);
        if ($validator->fails()) {
            return $this->fail($validator->errors()->first());
        }
        $geometry = $this->cleanGeometry($data['polygon']);
        if ($geometry === null) {
            return $this->fail(__('Zona sərhədi düzgün deyil və ya çox böyükdür.'));
        }

        $code = trim((string) ($data['code'] ?? '')) ?: $this->makeCode($data['name'], $existing?->id);
        if (Zone::query()->where('code', $code)->when($existing, fn ($q) => $q->whereKeyNot($existing->id))->exists()) {
            return $this->fail(__('":c" kodlu zona artıq var.', ['c' => $code]));
        }

        DB::transaction(function () use ($data, $existing, $geometry, $code) {
            $zone = $existing ?? new Zone;
            $zone->fill([
                'code' => $code,
                'name' => trim($data['name']),
                'color' => $data['color'],
                'city_osm_id' => $data['city_osm_id'] ?? null,
                'city_name' => $data['city_name'] ?? null,
                'mode' => $data['mode'],
                'polygon' => $geometry,
                'units' => $data['mode'] === 'units' ? array_values($data['units'] ?? []) : null,
                'delivery_days' => array_values(array_unique(array_map('intval', $data['delivery_days'] ?? []))),
                'warehouse_id' => ! empty($data['warehouse_id']) ? Warehouse::query()->whereKey($data['warehouse_id'])->value('id') : null,
                'note' => $data['note'] ?? null,
            ]);
            $zone->save();
            // Tenant-scoped lookups drop ids of other tenants.
            $zone->drivers()->sync(Driver::query()->whereIn('id', $data['driver_ids'] ?? [])->pluck('id'));
            $zone->vehicles()->sync(Vehicle::query()->whereIn('id', $data['vehicle_ids'] ?? [])->pluck('id'));
        });

        $changed = ZoneResource::reassignCustomers();
        Notification::make()->success()
            ->title($existing ? __('Zona yeniləndi') : __('Zona yaradıldı'))
            ->body(__(':n müştərinin zonası yeniləndi.', ['n' => $changed]))
            ->send();

        return $this->zones();
    }

    #[Renderless]
    public function deleteZone(int $id): ?array
    {
        abort_unless(Gate::allows('zones.delete'), 403);
        $zone = Zone::query()->findOrFail($id);
        $zone->delete();
        ZoneResource::reassignCustomers();
        Notification::make()->success()->title(__('Zona silindi: :n', ['n' => $zone->name]))->send();

        return $this->zones();
    }

    /** Round to 6 decimals, require closed rings, cap the number of points. */
    private function cleanGeometry(array $geometry): ?array
    {
        $polys = $geometry['type'] === 'MultiPolygon' ? $geometry['coordinates'] : [$geometry['coordinates']];
        $points = 0;
        $clean = [];
        foreach ($polys as $poly) {
            if (! is_array($poly) || $poly === []) {
                return null;
            }
            $rings = [];
            foreach ($poly as $ring) {
                if (! is_array($ring) || count($ring) < 4) {
                    return null;
                }
                $r = [];
                foreach ($ring as $pt) {
                    if (! is_array($pt) || count($pt) < 2 || ! is_numeric($pt[0]) || ! is_numeric($pt[1])
                        || abs((float) $pt[0]) > 180 || abs((float) $pt[1]) > 90) {
                        return null;
                    }
                    $r[] = [round((float) $pt[0], 6), round((float) $pt[1], 6)];
                }
                if ($r[0] !== $r[count($r) - 1]) {
                    $r[] = $r[0];
                }
                $points += count($r);
                $rings[] = $r;
            }
            $clean[] = $rings;
        }
        if ($points > self::MAX_POINTS) {
            return null;
        }

        return count($clean) === 1 ? ['type' => 'Polygon', 'coordinates' => $clean[0]] : ['type' => 'MultiPolygon', 'coordinates' => $clean];
    }

    private function makeCode(string $name, ?int $ignoreId): string
    {
        $base = Str::upper(Str::limit(Str::slug(Str::ascii($name), ''), 12, '')) ?: 'ZONA';
        $code = $base;
        for ($i = 2; Zone::query()->where('code', $code)->when($ignoreId, fn ($q) => $q->whereKeyNot($ignoreId))->exists(); $i++) {
            $code = $base.$i;
        }

        return $code;
    }

    private function fail(string $message): ?array
    {
        Notification::make()->danger()->title($message)->send();

        return null;
    }
}
