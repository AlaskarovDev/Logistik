<?php

namespace App\Http\Controllers\Api\V1;

use App\Models\Item;
use App\Models\Warehouse;
use App\Models\Wms\Receipt;
use App\Models\Wms\ReceiptLine;
use App\Models\Wms\StockLevel;
use App\Services\Wms\ReceivingService;
use App\Support\Modules;
use App\Support\Tenancy\CurrentTenant;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Warehouse stock and inbound notices (ASN) for the ERP. Requires the WMS module.
 */
class StockController extends ApiController
{
    public function __construct(private ReceivingService $receiving, private CurrentTenant $current)
    {
    }

    /**
     * Stock on hand per warehouse and item (base unit).
     *
     * `with_lots=1` splits the figures per lot (lot number and expiry date).
     */
    public function index(Request $request): JsonResponse
    {
        $this->assertWms();
        $data = $request->validate([
            'warehouse_code' => ['nullable', 'string', 'max:50'],
            'sku' => ['nullable', 'string', 'max:80'],
            'with_lots' => ['nullable', 'boolean'],
        ]);
        $withLots = (bool) ($data['with_lots'] ?? false);

        $query = StockLevel::query()
            ->join('items', 'items.id', '=', 'stock_levels.item_id')
            ->join('warehouses', 'warehouses.id', '=', 'stock_levels.warehouse_id')
            ->leftJoin('lots', 'lots.id', '=', 'stock_levels.lot_id')
            ->where('stock_levels.status', 'available')
            ->when($data['warehouse_code'] ?? null, fn ($q, $v) => $q->where('warehouses.code', $v))
            ->when($data['sku'] ?? null, fn ($q, $v) => $q->where('items.sku', $v))
            ->groupBy('warehouses.code', 'items.sku', 'items.external_id', 'items.unit')
            ->select('warehouses.code as warehouse_code', 'items.sku', 'items.external_id', 'items.unit')
            ->selectRaw('SUM(stock_levels.quantity) as on_hand, SUM(stock_levels.reserved_qty) as reserved')
            ->orderBy('warehouses.code')->orderBy('items.sku');

        if ($withLots) {
            $query->groupBy('lots.lot_no', 'lots.expiry_date')->addSelect('lots.lot_no', 'lots.expiry_date')->orderBy('lots.expiry_date');
        }

        return response()->json(['data' => $query->get()->map(fn ($r) => array_filter([
            'warehouse_code' => $r->warehouse_code,
            'sku' => $r->sku,
            'item_external_id' => $r->external_id,
            'unit' => $r->unit,
            'lot_no' => $withLots ? $r->lot_no : null,
            'expiry_date' => $withLots ? ($r->expiry_date ? substr((string) $r->expiry_date, 0, 10) : null) : null,
            'on_hand' => round((float) $r->on_hand, 3),
            'reserved' => round((float) $r->reserved, 3),
            'available' => round((float) $r->on_hand - (float) $r->reserved, 3),
        ], fn ($v) => $v !== null))]);
    }

    /**
     * Create or replace an inbound notice (ASN / purchase order to receive).
     *
     * Matches on (source, external_id); replacing is only possible before receiving starts (409 otherwise).
     */
    public function upsertReceipt(Request $request): JsonResponse
    {
        $this->assertWms();
        $data = $request->validate([
            'external_id' => ['required', 'string', 'max:100'],
            'warehouse_code' => ['required', 'string', 'max:50'],
            'supplier_name' => ['nullable', 'string', 'max:255'],
            'supplier_document' => ['nullable', 'string', 'max:60'],
            'expected_at' => ['nullable', 'date'],
            'notes' => ['nullable', 'string', 'max:2000'],
            'lines' => ['required', 'array', 'min:1', 'max:1000'],
            'lines.*.sku' => ['required_without:lines.*.item_external_id', 'nullable', 'string', 'max:80'],
            'lines.*.item_external_id' => ['nullable', 'string', 'max:100'],
            'lines.*.quantity' => ['required', 'numeric', 'gt:0'],
            'lines.*.unit' => ['nullable', 'string', 'max:20'],
            'lines.*.lot_no' => ['nullable', 'string', 'max:60'],
            'lines.*.expiry_date' => ['nullable', 'date'],
        ]);
        $source = $this->source($request);

        $warehouse = Warehouse::query()->where('code', $data['warehouse_code'])->first()
            ?? throw ValidationException::withMessages(['warehouse_code' => __('Anbar tapılmadı.')]);
        // An item is referenced by its SKU or, as in orders, by the sender's own id.
        $rows = collect($data['lines']);
        $bySku = Item::query()->with('units')->whereIn('sku', $rows->pluck('sku')->filter())->get()->keyBy('sku');
        $byExternal = Item::query()->with('units')->where('source', $source)
            ->whereIn('external_id', $rows->pluck('item_external_id')->filter())->get()->keyBy('external_id');
        $item = fn (array $l): ?Item => $bySku->get($l['sku'] ?? '') ?? $byExternal->get($l['item_external_id'] ?? '');
        $missing = $rows->reject(fn ($l) => $item($l))->map(fn ($l) => $l['sku'] ?? $l['item_external_id']);
        if ($missing->isNotEmpty()) {
            throw ValidationException::withMessages(['lines' => __('Məhsul tapılmadı: :s', ['s' => $missing->implode(', ')])]);
        }

        $lines = $rows->map(fn ($l) => [
            'item_id' => $item($l)->id,
            'expected_qty' => round($l['quantity'] * $item($l)->factorFor($l['unit'] ?? null), 3),
            'lot_no' => $l['lot_no'] ?? null,
            'expiry_date' => $l['expiry_date'] ?? null,
        ])->all();

        $existing = Receipt::query()->fromSource($source, $data['external_id'])->first();
        if ($existing && $existing->status !== 'expected') {
            return response()->json(['error' => ['code' => 'receipt_locked', 'message' => __('Qəbul artıq başlayıb və dəyişdirilə bilməz.')]], 409);
        }

        $receipt = DB::transaction(function () use ($existing, $data, $warehouse, $lines, $source) {
            if ($existing) {
                $existing->fill([
                    'warehouse_id' => $warehouse->id,
                    'supplier_name' => $data['supplier_name'] ?? null,
                    'supplier_document' => $data['supplier_document'] ?? null,
                    'expected_at' => $data['expected_at'] ?? null,
                    'notes' => $data['notes'] ?? null,
                ])->save();
                $existing->lines()->delete();
                foreach ($lines as $line) {
                    $existing->lines()->create($line);
                }

                return $existing;
            }

            return $this->receiving->create([
                'warehouse_id' => $warehouse->id,
                'supplier_name' => $data['supplier_name'] ?? null,
                'supplier_document' => $data['supplier_document'] ?? null,
                'expected_at' => $data['expected_at'] ?? null,
                'notes' => $data['notes'] ?? null,
                'external_id' => $data['external_id'],
                'source' => $source,
                'lines' => $lines,
            ]);
        });

        $this->log($request, 'receipt.upsert', 'receipt', $data['external_id'], 'ok', $existing ? 200 : 201);

        return response()->json(['data' => $this->receiptPayload($receipt->fresh('lines.item'))], $existing ? 200 : 201);
    }

    /** Receiving result of an inbound notice by its ERP id. */
    public function showReceipt(Request $request, string $externalId): JsonResponse
    {
        $this->assertWms();
        $receipt = Receipt::query()->fromSource($this->source($request), $externalId)->with('lines.item')->firstOrFail();

        return response()->json(['data' => $this->receiptPayload($receipt)]);
    }

    private function receiptPayload(Receipt $receipt): array
    {
        return [
            'number' => $receipt->number,
            'external_id' => $receipt->external_id,
            'status' => $receipt->status,
            'supplier_name' => $receipt->supplier_name,
            'expected_at' => $receipt->expected_at?->toDateString(),
            'received_at' => $receipt->received_at?->toIso8601String(),
            'lines' => $receipt->lines->map(fn (ReceiptLine $l) => [
                'sku' => $l->item->sku, 'expected_qty' => $l->expected_qty, 'received_qty' => $l->received_qty,
                'damaged_qty' => $l->damaged_qty, 'lot_no' => $l->lot_no, 'expiry_date' => $l->expiry_date?->toDateString(),
            ])->values(),
        ];
    }

    private function assertWms(): void
    {
        if (! $this->current->getOrFail()->hasModule(Modules::WMS)) {
            abort(response()->json(['error' => ['code' => 'module_disabled', 'message' => __('WMS modulu lisenziyada yoxdur.')]], 403));
        }
    }
}
