<?php

namespace App\Http\Controllers\Mobile;

use App\Http\Controllers\Controller;
use App\Models\IdempotencyKey;
use App\Models\Item;
use App\Models\ItemUnit;
use App\Models\Order;
use App\Models\Warehouse;
use App\Models\Wms\CountSession;
use App\Models\Wms\Location;
use App\Models\Wms\PickList;
use App\Models\Wms\Receipt;
use App\Models\Wms\ReceiptLine;
use App\Models\Wms\StockLevel;
use App\Models\Wms\WarehouseTask;
use App\Services\Wms\CountService;
use App\Services\Wms\PackingService;
use App\Services\Wms\PickingService;
use App\Services\Wms\ReceivingService;
use App\Services\Wms\StockException;
use App\Services\Wms\StockService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

/** Warehouse (scanner) app: put-away, picking, loading, receiving and counting. */
class WarehouseController extends Controller
{
    public function __construct(
        private ReceivingService $receiving,
        private PickingService $picking,
        private CountService $counting,
        private StockService $stock,
    ) {
    }

    public function warehouses(): JsonResponse
    {
        return response()->json(['data' => Warehouse::query()->where('is_active', true)->orderBy('name')->get()
            ->map(fn (Warehouse $w) => ['id' => $w->id, 'code' => $w->code, 'name' => $w->name])]);
    }

    /** Resolve a scanned barcode to a bin, an item (incl. unit barcodes) or an order. */
    public function scan(Request $request): JsonResponse
    {
        $data = $request->validate(['code' => ['required', 'string', 'max:100'], 'warehouse_id' => ['nullable', 'integer']]);
        $code = trim($data['code']);

        $location = Location::query()->where(fn ($q) => $q->where('barcode', $code)->orWhere('code', $code))
            ->when($data['warehouse_id'] ?? null, fn ($q, $w) => $q->where('warehouse_id', $w))->first();
        if ($location) {
            return response()->json(['type' => 'location', 'data' => $this->locationPayload($location)]);
        }

        if ($package = PackingService::find($code)) {
            $package->load('order');

            return response()->json(['type' => 'package', 'data' => ['id' => $package->id, 'sscc' => $package->sscc, 'no' => $package->no, 'type' => $package->type,
                'loaded' => $package->loaded_at !== null, 'order_id' => $package->order_id, 'order' => $package->order->number, 'trip_id' => $package->order->trip_id]]);
        }

        $unit = ItemUnit::query()->with('item')->where('barcode', $code)->first();
        $item = $unit?->item ?? Item::query()->where('barcode', $code)->orWhere('sku', $code)->first();
        if ($item) {
            return response()->json(['type' => 'item', 'data' => $this->itemPayload($item) + [
                'scanned_unit' => $unit?->unit ?? $item->unit,
                'factor' => $unit?->factor ?? 1.0,
            ]]);
        }

        $order = Order::query()->where('number', $code)->orWhere('external_id', $code)->first();
        if ($order) {
            return response()->json(['type' => 'order', 'data' => ['id' => $order->id, 'number' => $order->number, 'status' => $order->status->value, 'trip_id' => $order->trip_id]]);
        }

        return $this->error(404, 'not_found', __('Barkod tanınmadı: :c', ['c' => $code]));
    }

    public function stock(Request $request): JsonResponse
    {
        abort_unless(Gate::allows('stock.view'), 403);
        $data = $request->validate(['location_id' => ['nullable', 'integer'], 'item_id' => ['nullable', 'integer'], 'warehouse_id' => ['nullable', 'integer']]);

        $levels = StockLevel::query()->with(['item', 'lot', 'location'])->where('quantity', '>', 0)
            ->when($data['location_id'] ?? null, fn ($q, $v) => $q->where('location_id', $v))
            ->when($data['item_id'] ?? null, fn ($q, $v) => $q->where('item_id', $v))
            ->when($data['warehouse_id'] ?? null, fn ($q, $v) => $q->where('warehouse_id', $v))
            ->orderBy('location_id')->orderBy('item_id')->limit(500)->get();

        return response()->json(['data' => $levels->map(fn (StockLevel $l) => [
            'location' => $l->location?->code, 'sku' => $l->item?->sku, 'item' => $l->item?->name, 'unit' => $l->item?->unit,
            'lot' => $l->lot?->lot_no, 'expiry' => $l->lot?->expiry_date?->toDateString(), 'status' => $l->status,
            'quantity' => $l->quantity, 'reserved' => $l->reserved_qty, 'free' => $l->freeQty(),
        ])]);
    }

    // --- tasks (put-away / replenish / move) ------------------------------

    public function tasks(Request $request): JsonResponse
    {
        $data = $request->validate(['warehouse_id' => ['required', 'integer'], 'type' => ['nullable', 'in:putaway,replenish,move']]);
        abort_unless(Gate::any(['receipts.receive', 'picking.execute']), 403);

        $tasks = WarehouseTask::query()->with(['item', 'lot', 'fromLocation', 'toLocation'])
            ->where('warehouse_id', $data['warehouse_id'])->whereIn('status', ['open', 'in_progress'])
            ->whereIn('type', isset($data['type']) ? [$data['type']] : ['putaway', 'replenish', 'move'])
            ->orderBy('id')->limit(300)->get();

        return response()->json(['data' => $tasks->map(fn (WarehouseTask $t) => $this->taskPayload($t))]);
    }

    public function confirmTask(Request $request, WarehouseTask $task): JsonResponse
    {
        $data = $request->validate([
            'client_uuid' => ['required', 'uuid'],
            'qty' => ['required', 'numeric', 'min:0'],
            'to_location_code' => ['nullable', 'string', 'max:64'],
            'from_location_code' => ['nullable', 'string', 'max:64'],
        ]);

        if ($task->client_uuid === $data['client_uuid']) {
            return response()->json(['data' => $this->taskPayload($task->load(['item', 'lot', 'fromLocation', 'toLocation']))]);
        }
        if (isset($data['from_location_code']) && $task->fromLocation && ! in_array($data['from_location_code'], [$task->fromLocation->code, $task->fromLocation->barcode], true)) {
            return $this->error(409, 'wrong_location', __('Yanlış yer skan edildi. Gözlənilən: :c', ['c' => $task->fromLocation->code]));
        }

        return $this->guard(function () use ($task, $data, $request) {
            if ($task->type === 'pick') {
                abort_unless(Gate::allows('picking.execute'), 403);
                $task = $this->picking->confirmPick($task, (float) $data['qty'], $request->user()->id, $data['client_uuid']);
            } else {
                abort_unless(Gate::any(['receipts.receive', 'picking.execute']), 403);
                $to = isset($data['to_location_code'])
                    ? Location::query()->where('warehouse_id', $task->warehouse_id)->where(fn ($q) => $q->where('code', $data['to_location_code'])->orWhere('barcode', $data['to_location_code']))->first()
                    : null;
                if (isset($data['to_location_code']) && $to === null) {
                    throw new StockException(__('Yer tapılmadı: :c', ['c' => $data['to_location_code']]), 'location_not_found');
                }
                $task = $this->receiving->confirmMoveTask($task, $to, (float) $data['qty'], $request->user()->id, $data['client_uuid']);
            }

            return $this->taskPayload($task->fresh()->load(['item', 'lot', 'fromLocation', 'toLocation']));
        });
    }

    // --- picking & loading ------------------------------------------------

    public function pickLists(Request $request): JsonResponse
    {
        abort_unless(Gate::allows('picking.execute'), 403);
        $data = $request->validate(['warehouse_id' => ['required', 'integer']]);

        $lists = PickList::query()->with(['trip.vehicle', 'trip.driver'])->where('warehouse_id', $data['warehouse_id'])
            ->whereIn('status', ['open', 'in_progress', 'picked'])->orderBy('id')->get();

        return response()->json(['data' => $lists->map(fn (PickList $l) => [
            'id' => $l->id, 'number' => $l->number, 'status' => $l->status,
            'trip' => $l->trip?->number, 'vehicle' => $l->trip?->vehicle?->plate, 'driver' => $l->trip?->driver?->name,
            'open_tasks' => $l->tasks()->whereIn('status', ['open', 'in_progress'])->count(),
            'total_tasks' => $l->tasks()->count(),
        ])]);
    }

    /** Batch view: one row per bin + item in walk order, with the per-stop split. */
    public function pickList(PickList $pickList): JsonResponse
    {
        abort_unless(Gate::allows('picking.execute'), 403);

        $groups = $this->picking->batchView($pickList)->map(fn (array $g) => [
            'location' => $g['location']?->code,
            'location_barcode' => $g['location']?->barcode,
            'sku' => $g['item']->sku,
            'item' => $g['item']->name,
            'barcode' => $g['item']->barcode,
            'unit' => $g['item']->unit,
            'lot' => $g['lot']?->lot_no,
            'expiry' => $g['lot']?->expiry_date?->toDateString(),
            'qty' => $g['qty'],
            'done' => $g['done'],
            'tasks' => $g['tasks']->map(fn (WarehouseTask $t) => [
                'id' => $t->id, 'status' => $t->status, 'qty' => $t->quantity, 'done' => $t->done_qty,
                'stop' => $t->orderLine?->order?->tripStop?->sequence, 'order' => $t->orderLine?->order?->number,
            ])->values(),
        ]);

        $orders = Order::query()->where('trip_id', $pickList->trip_id)->with('tripStop')->orderBy('id')->get();

        return response()->json(['data' => [
            'id' => $pickList->id, 'number' => $pickList->number, 'status' => $pickList->status,
            'groups' => $groups,
            'orders' => $orders->sortByDesc(fn (Order $o) => $o->tripStop?->sequence)->values()->map(fn (Order $o) => [
                'id' => $o->id, 'number' => $o->number, 'status' => $o->status->value, 'stop' => $o->tripStop?->sequence,
            ]),
        ]]);
    }

    /** Dock scan: load one order (by id or scanned number) onto the vehicle. */
    public function load(Request $request, PickList $pickList): JsonResponse
    {
        abort_unless(Gate::allows('picking.execute'), 403);
        $data = $request->validate(['order_id' => ['required_without:code', 'nullable', 'integer'], 'code' => ['nullable', 'string', 'max:100']]);

        if (! isset($data['order_id']) && ($package = PackingService::find($data['code']))) {
            return $this->guard(function () use ($pickList, $package, $request) {
                $r = app(PackingService::class)->load($pickList, $package, $request->user()->id);

                return ['order' => ['id' => $r['order']->id, 'status' => $r['order']->status->value], 'packages' => ['loaded' => $r['loaded'], 'total' => $r['total']], 'pick_list_status' => $pickList->fresh()->status];
            });
        }

        $order = isset($data['order_id'])
            ? Order::query()->find($data['order_id'])
            : Order::query()->where('number', $data['code'])->orWhere('external_id', $data['code'])->first();
        if ($order === null) {
            return $this->error(404, 'not_found', __('Sifariş tapılmadı.'));
        }

        return $this->guard(fn () => ['order' => ['id' => $order->id, 'status' => $this->picking->loadOrder($pickList, $order, $request->user()->id)->status->value], 'pick_list_status' => $pickList->fresh()->status]);
    }

    // --- receiving -------------------------------------------------------

    public function receipts(Request $request): JsonResponse
    {
        abort_unless(Gate::allows('receipts.receive'), 403);
        $data = $request->validate(['warehouse_id' => ['required', 'integer']]);

        return response()->json(['data' => Receipt::query()->where('warehouse_id', $data['warehouse_id'])
            ->whereIn('status', ['expected', 'receiving'])->orderBy('expected_at')->orderBy('id')->get()
            ->map(fn (Receipt $r) => ['id' => $r->id, 'number' => $r->number, 'status' => $r->status, 'supplier' => $r->supplier_name, 'expected_at' => $r->expected_at?->toDateString(), 'blind' => $r->blind])]);
    }

    public function receipt(Receipt $receipt): JsonResponse
    {
        abort_unless(Gate::allows('receipts.receive'), 403);
        $receipt->load('lines.item');

        return response()->json(['data' => [
            'id' => $receipt->id, 'number' => $receipt->number, 'status' => $receipt->status, 'blind' => $receipt->blind,
            'lines' => $receipt->lines->map(fn (ReceiptLine $l) => [
                'id' => $l->id, 'sku' => $l->item->sku, 'item' => $l->item->name, 'barcode' => $l->item->barcode, 'unit' => $l->item->unit,
                'expected_qty' => $receipt->blind ? null : $l->expected_qty,
                'received_qty' => $l->received_qty, 'damaged_qty' => $l->damaged_qty,
                'track_lots' => $l->item->track_lots, 'track_expiry' => $l->item->track_expiry,
                'lot_no' => $l->lot_no, 'expiry_date' => $l->expiry_date?->toDateString(),
            ]),
        ]]);
    }

    public function receiveLine(Request $request, Receipt $receipt, ReceiptLine $line): JsonResponse
    {
        abort_unless(Gate::allows('receipts.receive'), 403);
        abort_unless($line->receipt_id === $receipt->id, 404);
        $data = $request->validate([
            'client_uuid' => ['nullable', 'uuid'],
            'qty' => ['required', 'numeric', 'min:0'],
            'damaged_qty' => ['nullable', 'numeric', 'min:0'],
            'lot_no' => ['nullable', 'string', 'max:60'],
            'expiry_date' => ['nullable', 'date'],
        ]);

        // Receiving adds quantity, so a retried request must not be applied twice.
        $key = isset($data['client_uuid']) ? 'receive:'.$data['client_uuid'] : null;
        if ($key !== null && ($done = IdempotencyKey::query()->whereNull('api_client_id')->where('key', $key)->first())) {
            return response()->json(json_decode((string) $done->response_body, true), (int) $done->response_status);
        }

        $response = $this->guard(fn () => ['received_qty' => $this->receiving->receiveLine($line, (float) $data['qty'], (float) ($data['damaged_qty'] ?? 0), $data['lot_no'] ?? null, $data['expiry_date'] ?? null, $request->user()->id)->received_qty]);

        if ($key !== null && $response->getStatusCode() === 200) {
            IdempotencyKey::query()->create([
                'key' => $key, 'method' => 'POST', 'path' => substr($request->path(), 0, 255),
                'request_hash' => hash('sha256', json_encode($data)), 'response_status' => 200, 'response_body' => $response->getContent(),
            ]);
        }

        return $response;
    }

    public function closeReceipt(Request $request, Receipt $receipt): JsonResponse
    {
        abort_unless(Gate::allows('receipts.receive'), 403);

        return $this->guard(fn () => ['status' => $this->receiving->close($receipt, $request->user()->id)->status]);
    }

    // --- counting --------------------------------------------------------

    public function counts(Request $request): JsonResponse
    {
        abort_unless(Gate::allows('counts.execute'), 403);
        $data = $request->validate(['warehouse_id' => ['required', 'integer']]);

        return response()->json(['data' => CountSession::query()->where('warehouse_id', $data['warehouse_id'])->where('status', 'counting')
            ->orderBy('id')->get()->map(fn (CountSession $s) => ['id' => $s->id, 'number' => $s->number, 'blind' => $s->blind])]);
    }

    public function countSession(CountSession $countSession): JsonResponse
    {
        abort_unless(Gate::allows('counts.execute'), 403);
        $countSession->load(['lines.location', 'lines.item', 'lines.lot']);

        return response()->json(['data' => [
            'id' => $countSession->id, 'number' => $countSession->number, 'blind' => $countSession->blind,
            'lines' => $countSession->lines->sortBy(fn ($l) => [$l->location->walk_sequence, $l->location->code])->values()->map(fn ($l) => [
                'location' => $l->location->code, 'sku' => $l->item->sku, 'item' => $l->item->name, 'lot' => $l->lot?->lot_no,
                'expected_qty' => $countSession->blind ? null : $l->expected_qty, 'counted_qty' => $l->counted_qty,
            ]),
        ]]);
    }

    public function count(Request $request, CountSession $countSession): JsonResponse
    {
        abort_unless(Gate::allows('counts.execute'), 403);
        $data = $request->validate([
            'location_code' => ['required', 'string', 'max:64'],
            'item_code' => ['required', 'string', 'max:100'],
            'qty' => ['required', 'numeric', 'min:0'],
            'lot_no' => ['nullable', 'string', 'max:60'],
        ]);

        $location = Location::query()->where('warehouse_id', $countSession->warehouse_id)
            ->where(fn ($q) => $q->where('code', $data['location_code'])->orWhere('barcode', $data['location_code']))->first();
        $item = Item::query()->where('sku', $data['item_code'])->orWhere('barcode', $data['item_code'])->first();
        if ($location === null || $item === null) {
            return $this->error(404, 'not_found', __('Yer və ya məhsul tapılmadı.'));
        }
        $lotId = isset($data['lot_no']) ? $this->stock->lot($item, $data['lot_no'])?->id : null;

        return $this->guard(fn () => ['counted_qty' => $this->counting->count($countSession, $location, $item, (float) $data['qty'], $lotId, $request->user()->id)->counted_qty]);
    }

    // ---------------------------------------------------------------------

    private function guard(callable $callback): JsonResponse
    {
        try {
            return response()->json(['data' => $callback()]);
        } catch (StockException $e) {
            return $this->error(409, $e->errorCode, $e->getMessage());
        }
    }

    private function taskPayload(WarehouseTask $t): array
    {
        return [
            'id' => $t->id, 'type' => $t->type, 'status' => $t->status,
            'sku' => $t->item?->sku, 'item' => $t->item?->name, 'barcode' => $t->item?->barcode, 'unit' => $t->item?->unit,
            'lot' => $t->lot?->lot_no, 'expiry' => $t->lot?->expiry_date?->toDateString(),
            'from' => $t->fromLocation?->code, 'to' => $t->toLocation?->code,
            'qty' => $t->quantity, 'done' => $t->done_qty,
        ];
    }

    private function locationPayload(Location $l): array
    {
        return ['id' => $l->id, 'code' => $l->code, 'type' => $l->type, 'warehouse_id' => $l->warehouse_id];
    }

    private function itemPayload(Item $i): array
    {
        return ['id' => $i->id, 'sku' => $i->sku, 'name' => $i->name, 'barcode' => $i->barcode, 'unit' => $i->unit, 'track_lots' => $i->track_lots, 'track_expiry' => $i->track_expiry];
    }

    private function error(int $status, string $code, string $message): JsonResponse
    {
        return response()->json(['error' => ['code' => $code, 'message' => $message]], $status);
    }
}
