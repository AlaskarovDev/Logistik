<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Resources\CustomerResource;
use App\Http\Resources\ItemResource;
use App\Http\Resources\WarehouseResource;
use App\Models\Customer;
use App\Models\Item;
use App\Models\Reason;
use App\Models\Warehouse;
use App\Services\MasterDataService;
use App\Support\Validation\PayloadRules;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

/**
 * Master data: customers, items and warehouses.
 *
 * Upserts match on (source, external_id) first, then on the business code
 * (customer `code`, item `sku`, warehouse `code`).
 */
class CatalogController extends ApiController
{
    public function __construct(private MasterDataService $service)
    {
    }

    /**
     * List customers.
     *
     * @queryParam updated_since string ISO-8601 timestamp for incremental sync.
     * @queryParam code string Exact customer code.
     */
    public function customers(Request $request): AnonymousResourceCollection
    {
        return CustomerResource::collection($this->filtered(Customer::query(), $request, 'code')->paginate($this->perPage($request)));
    }

    /** Create or update one customer. */
    public function upsertCustomer(Request $request): JsonResponse
    {
        $data = $request->validate(PayloadRules::customer());
        [$customer, $created] = $this->service->upsertCustomer($data, $this->source($request));
        $this->log($request, 'customer.upsert', 'customer', $data['external_id'] ?? $data['code'], 'ok', $created ? 201 : 200);

        return (new CustomerResource($customer))->response()->setStatusCode($created ? 201 : 200);
    }

    /** Create or update up to 500 customers. Each item is validated separately. */
    public function batchCustomers(Request $request): JsonResponse
    {
        $source = $this->source($request);

        return $this->batch($request, PayloadRules::customer(), 'customer', fn (array $d) => $this->service->upsertCustomer($d, $source));
    }

    /** List items (products). */
    public function items(Request $request): AnonymousResourceCollection
    {
        return ItemResource::collection($this->filtered(Item::query()->with('units'), $request, 'sku')->paginate($this->perPage($request)));
    }

    /** Create or update one item, including its alternative units. */
    public function upsertItem(Request $request): JsonResponse
    {
        $data = $request->validate(PayloadRules::item());
        [$item, $created] = $this->service->upsertItem($data, $this->source($request));
        $this->log($request, 'item.upsert', 'item', $data['external_id'] ?? $data['sku'], 'ok', $created ? 201 : 200);

        return (new ItemResource($item->load('units')))->response()->setStatusCode($created ? 201 : 200);
    }

    /** Create or update up to 500 items. */
    public function batchItems(Request $request): JsonResponse
    {
        $source = $this->source($request);

        return $this->batch($request, PayloadRules::item(), 'item', fn (array $d) => $this->service->upsertItem($d, $source));
    }

    /** List warehouses / depots. */
    public function warehouses(Request $request): AnonymousResourceCollection
    {
        return WarehouseResource::collection($this->filtered(Warehouse::query(), $request, 'code')->paginate($this->perPage($request)));
    }

    /** Create or update one warehouse. */
    public function upsertWarehouse(Request $request): JsonResponse
    {
        $data = $request->validate(PayloadRules::warehouse());
        [$warehouse, $created] = $this->service->upsertWarehouse($data, $this->source($request));
        $this->log($request, 'warehouse.upsert', 'warehouse', $data['external_id'] ?? $data['code'], 'ok', $created ? 201 : 200);

        return (new WarehouseResource($warehouse))->response()->setStatusCode($created ? 201 : 200);
    }

    /** Reason codes (delivery failure, partial delivery, returns ...). */
    public function reasons(): JsonResponse
    {
        return response()->json(['data' => Reason::query()->where('is_active', true)->orderBy('kind')->orderBy('sort')->get()
            ->map(fn (Reason $r) => ['kind' => $r->kind->value, 'code' => $r->code, 'name' => $r->name])]);
    }

    private function filtered(Builder $query, Request $request, string $codeField): Builder
    {
        $request->validate([
            'updated_since' => ['nullable', 'date'],
            $codeField => ['nullable', 'string', 'max:80'],
            'external_id' => ['nullable', 'string', 'max:100'],
            'per_page' => ['nullable', 'integer', 'between:1,500'],
        ]);

        return $query
            ->when($request->query('updated_since'), fn ($q, $v) => $q->where('updated_at', '>=', \Illuminate\Support\Carbon::parse($v)))
            ->when($request->query($codeField), fn ($q, $v) => $q->where($codeField, $v))
            ->when($request->query('external_id'), fn ($q, $v) => $q->where('external_id', $v))
            ->orderBy('id');
    }

    private function perPage(Request $request): int
    {
        return (int) $request->query('per_page', 100);
    }
}
