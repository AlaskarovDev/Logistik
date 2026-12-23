<?php

namespace App\Services;

use App\Models\Customer;
use App\Models\Item;
use App\Models\Region;
use App\Models\Warehouse;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;

/**
 * Idempotent upserts of catalog data coming from an ERP, the API or Excel.
 * Matching order: (source, external_id) first, then the business code.
 * Input arrays are expected to be validated already.
 */
class MasterDataService
{
    public const CUSTOMER_FIELDS = [
        'code', 'name', 'legal_name', 'tax_id', 'phone', 'email', 'contact_person', 'address', 'city', 'district',
        'lat', 'lng', 'delivery_days', 'window_from', 'window_to', 'service_minutes', 'payment_terms', 'credit_limit',
        'notes', 'is_active', 'salesman_code',
    ];

    public const ITEM_FIELDS = [
        'sku', 'name', 'barcode', 'category', 'brand', 'unit', 'weight_kg', 'volume_m3', 'price', 'vat_rate',
        'track_lots', 'track_expiry', 'track_serials', 'shelf_life_days', 'is_active',
        'requires_cold', 'qty_per_pallet',
    ];

    public const WAREHOUSE_FIELDS = ['code', 'name', 'type', 'address', 'city', 'lat', 'lng', 'phone', 'manager_name', 'is_active'];

    /** @return array{0: Customer, 1: bool} model and whether it was created */
    public function upsertCustomer(array $data, string $source): array
    {
        return DB::transaction(function () use ($data, $source) {
            [$customer, $created] = $this->upsert(Customer::class, 'code', self::CUSTOMER_FIELDS, $data, $source);
            if (filled($data['region_code'] ?? null)) {
                $customer->region_id = $this->region($data['region_code'])->id;
                $customer->saveQuietly();
            }

            return [$customer, $created];
        });
    }

    /** Regions are referenced by code; unknown codes are created on the fly. */
    public function region(string $code): Region
    {
        return Region::query()->firstOrCreate(['code' => trim($code)], ['name' => trim($code)]);
    }

    /** @return array{0: Item, 1: bool} */
    public function upsertItem(array $data, string $source): array
    {
        return DB::transaction(function () use ($data, $source) {
            [$item, $created] = $this->upsert(Item::class, 'sku', self::ITEM_FIELDS, $data, $source);

            if (array_key_exists('units', $data) && is_array($data['units'])) {
                $keep = [];
                foreach ($data['units'] as $unit) {
                    $keep[] = $unit['unit'];
                    $item->units()->updateOrCreate(['unit' => $unit['unit']], Arr::only($unit, ['factor', 'barcode', 'weight_kg', 'volume_m3']));
                }
                $item->units()->whereNotIn('unit', $keep)->delete();
            }

            return [$item, $created];
        });
    }

    /** @return array{0: Warehouse, 1: bool} */
    public function upsertWarehouse(array $data, string $source): array
    {
        return $this->upsert(Warehouse::class, 'code', self::WAREHOUSE_FIELDS, $data, $source);
    }

    /**
     * @template T of Model
     *
     * @param  class-string<T>  $class
     * @param  list<string>  $fields
     * @return array{0: T, 1: bool}
     */
    private function upsert(string $class, string $codeField, array $fields, array $data, string $source): array
    {
        $externalId = isset($data['external_id']) ? (string) $data['external_id'] : null;

        $model = null;
        if ($externalId !== null && $externalId !== '') {
            $model = $class::query()->withTrashed()->fromSource($source, $externalId)->first();
        }
        $model ??= $class::query()->withTrashed()->where($codeField, $data[$codeField])->first();

        $created = $model === null;
        $model ??= new $class;

        $model->fill(Arr::only($data, $fields));
        $model->source = $created ? $source : ($model->source ?: $source);
        if ($externalId !== null && $externalId !== '') {
            $model->source = $source;
            $model->external_id = $externalId;
        }
        if (method_exists($model, 'trashed') && $model->trashed()) {
            $model->deleted_at = null;
        }

        $model->save();

        return [$model, $created];
    }
}
