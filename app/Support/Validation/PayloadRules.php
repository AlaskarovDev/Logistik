<?php

namespace App\Support\Validation;

use App\Enums\OrderType;
use App\Enums\PaymentMethod;
use App\Enums\WarehouseType;
use Illuminate\Validation\Rule;

/**
 * Validation rules for inbound payloads, shared by the REST API, Excel import
 * and ERP connectors so every channel accepts exactly the same data.
 */
final class PayloadRules
{
    /** An id of another system; numeric ids are accepted as well. */
    private static function reference(string $attribute, mixed $value, \Closure $fail): void
    {
        if (! is_string($value) && ! is_int($value)) {
            $fail(__('validation.string', ['attribute' => $attribute]));
        }
    }

    public static function customer(string $p = ''): array
    {
        return [
            "{$p}external_id" => ['nullable', 'string', 'max:100'],
            "{$p}code" => ['required', 'string', 'max:50'],
            "{$p}name" => ['required', 'string', 'max:255'],
            "{$p}legal_name" => ['nullable', 'string', 'max:255'],
            "{$p}tax_id" => ['nullable', 'string', 'max:32'],
            "{$p}phone" => ['nullable', 'string', 'max:32'],
            "{$p}email" => ['nullable', 'email', 'max:255'],
            "{$p}contact_person" => ['nullable', 'string', 'max:255'],
            "{$p}address" => ['nullable', 'string', 'max:255'],
            "{$p}city" => ['nullable', 'string', 'max:100'],
            "{$p}district" => ['nullable', 'string', 'max:100'],
            "{$p}region_code" => ['nullable', 'string', 'max:30'],
            "{$p}salesman_code" => ['nullable', 'string', 'max:50'],
            "{$p}lat" => ['nullable', 'numeric', 'between:-90,90'],
            "{$p}lng" => ['nullable', 'numeric', 'between:-180,180'],
            "{$p}delivery_days" => ['nullable', 'array'],
            "{$p}delivery_days.*" => ['integer', 'between:1,7'],
            "{$p}window_from" => ['nullable', 'date_format:H:i'],
            "{$p}window_to" => ['nullable', 'date_format:H:i'],
            "{$p}service_minutes" => ['nullable', 'integer', 'between:0,600'],
            "{$p}payment_terms" => ['nullable', Rule::in(['cash', 'credit'])],
            "{$p}credit_limit" => ['nullable', 'numeric', 'min:0'],
            "{$p}notes" => ['nullable', 'string', 'max:2000'],
            "{$p}is_active" => ['nullable', 'boolean'],
        ];
    }

    public static function item(string $p = ''): array
    {
        return [
            "{$p}external_id" => ['nullable', 'string', 'max:100'],
            "{$p}sku" => ['required', 'string', 'max:80'],
            "{$p}name" => ['required', 'string', 'max:255'],
            "{$p}barcode" => ['nullable', 'string', 'max:64'],
            "{$p}category" => ['nullable', 'string', 'max:120'],
            "{$p}brand" => ['nullable', 'string', 'max:120'],
            "{$p}unit" => ['nullable', 'string', 'max:20'],
            "{$p}weight_kg" => ['nullable', 'numeric', 'min:0'],
            "{$p}volume_m3" => ['nullable', 'numeric', 'min:0'],
            "{$p}price" => ['nullable', 'numeric', 'min:0'],
            "{$p}vat_rate" => ['nullable', 'numeric', 'between:0,100'],
            "{$p}track_lots" => ['nullable', 'boolean'],
            "{$p}track_expiry" => ['nullable', 'boolean'],
            "{$p}track_serials" => ['nullable', 'boolean'],
            "{$p}shelf_life_days" => ['nullable', 'integer', 'min:0'],
            "{$p}requires_cold" => ['nullable', 'boolean'],
            "{$p}qty_per_pallet" => ['nullable', 'numeric', 'gt:0'],
            "{$p}is_active" => ['nullable', 'boolean'],
            "{$p}units" => ['nullable', 'array', 'max:20'],
            "{$p}units.*.unit" => ['required', 'string', 'max:20'],
            "{$p}units.*.factor" => ['required', 'numeric', 'gt:0'],
            "{$p}units.*.barcode" => ['nullable', 'string', 'max:64'],
            "{$p}units.*.weight_kg" => ['nullable', 'numeric', 'min:0'],
            "{$p}units.*.volume_m3" => ['nullable', 'numeric', 'min:0'],
        ];
    }

    public static function warehouse(string $p = ''): array
    {
        return [
            "{$p}external_id" => ['nullable', 'string', 'max:100'],
            "{$p}code" => ['required', 'string', 'max:50'],
            "{$p}name" => ['required', 'string', 'max:255'],
            "{$p}type" => ['nullable', Rule::enum(WarehouseType::class)],
            "{$p}address" => ['nullable', 'string', 'max:255'],
            "{$p}city" => ['nullable', 'string', 'max:100'],
            "{$p}lat" => ['nullable', 'numeric', 'between:-90,90'],
            "{$p}lng" => ['nullable', 'numeric', 'between:-180,180'],
            "{$p}phone" => ['nullable', 'string', 'max:32'],
            "{$p}manager_name" => ['nullable', 'string', 'max:255'],
            "{$p}is_active" => ['nullable', 'boolean'],
        ];
    }

    public static function order(string $p = ''): array
    {
        return [
            "{$p}external_id" => ['nullable', 'string', 'max:100'],
            "{$p}number" => ['nullable', 'string', 'max:60'],
            "{$p}waybill_no" => ['nullable', 'string', 'max:60'],
            "{$p}salesman_code" => ['nullable', 'string', 'max:50'],
            "{$p}region_code" => ['nullable', 'string', 'max:30'],
            "{$p}total_boxes" => ['nullable', 'numeric', 'min:0'],
            "{$p}type" => ['nullable', Rule::enum(OrderType::class)],
            "{$p}customer_code" => ["required_without_all:{$p}customer,{$p}customer_external_id", 'nullable', 'string', 'max:50'],
            "{$p}customer_external_id" => ['nullable', 'string', 'max:100'],
            "{$p}customer" => ["required_without_all:{$p}customer_code,{$p}customer_external_id", 'nullable', 'array'],
            "{$p}customer.code" => ["required_with:{$p}customer", 'string', 'max:50'],
            "{$p}customer.external_id" => ['nullable', 'string', 'max:100'],
            "{$p}customer.name" => ['nullable', 'string', 'max:255'],
            "{$p}customer.address" => ['nullable', 'string', 'max:255'],
            "{$p}customer.phone" => ['nullable', 'string', 'max:32'],
            "{$p}customer.city" => ['nullable', 'string', 'max:100'],
            "{$p}customer.tax_id" => ['nullable', 'string', 'max:32'],
            "{$p}customer.lat" => ['nullable', 'numeric', 'between:-90,90'],
            "{$p}customer.lng" => ['nullable', 'numeric', 'between:-180,180'],
            "{$p}warehouse_code" => ['nullable', 'string', 'max:50'],
            "{$p}order_date" => ['nullable', 'date'],
            "{$p}delivery_date" => ['nullable', 'date'],
            "{$p}window_from" => ['nullable', 'date_format:H:i'],
            "{$p}window_to" => ['nullable', 'date_format:H:i'],
            "{$p}priority" => ['nullable', 'integer', 'between:-100,100'],
            "{$p}payment_method" => ['nullable', Rule::enum(PaymentMethod::class)],
            "{$p}cod_amount" => ['nullable', 'numeric', 'min:0'],
            "{$p}delivery_fee" => ['nullable', 'numeric', 'min:0'],
            "{$p}currency" => ['nullable', 'string', 'size:3'],
            "{$p}ship_to_name" => ['nullable', 'string', 'max:255'],
            "{$p}ship_to_address" => ['nullable', 'string', 'max:255'],
            "{$p}ship_to_phone" => ['nullable', 'string', 'max:32'],
            "{$p}lat" => ['nullable', 'numeric', 'between:-90,90'],
            "{$p}lng" => ['nullable', 'numeric', 'between:-180,180'],
            "{$p}notes" => ['nullable', 'string', 'max:2000'],
            "{$p}meta" => ['nullable', 'array'],
            "{$p}lines" => ['required', 'array', 'min:1', 'max:1000'],
            "{$p}lines.*.line_no" => ['nullable', 'integer', 'min:1'],
            "{$p}lines.*.external_line_id" => ['nullable', self::reference(...), 'max:100'],
            "{$p}lines.*.sku" => ['required_without_all:'.$p.'lines.*.name,'.$p.'lines.*.item_external_id', 'nullable', 'string', 'max:80'],
            "{$p}lines.*.item_external_id" => ['nullable', 'string', 'max:100'],
            "{$p}lines.*.name" => ['nullable', 'string', 'max:255'],
            "{$p}lines.*.unit" => ['nullable', 'string', 'max:20'],
            "{$p}lines.*.unit_factor" => ['nullable', 'numeric', 'gt:0'],
            "{$p}lines.*.quantity" => ['required', 'numeric', 'gt:0'],
            "{$p}lines.*.unit_price" => ['nullable', 'numeric', 'min:0'],
            "{$p}lines.*.discount" => ['nullable', 'numeric', 'min:0'],
            "{$p}lines.*.amount" => ['nullable', 'numeric'],
            "{$p}lines.*.weight_kg" => ['nullable', 'numeric', 'min:0'],
            "{$p}lines.*.volume_m3" => ['nullable', 'numeric', 'min:0'],
            "{$p}lines.*.boxes" => ['nullable', 'numeric', 'min:0'],
            "{$p}lines.*.lot_no" => ['nullable', 'string', 'max:60'],
        ];
    }
}
