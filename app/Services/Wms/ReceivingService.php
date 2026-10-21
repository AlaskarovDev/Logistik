<?php

namespace App\Services\Wms;

use App\Models\Item;
use App\Models\Wms\Location;
use App\Models\Wms\LocationItem;
use App\Models\Wms\Receipt;
use App\Models\Wms\ReceiptLine;
use App\Models\Wms\StockLevel;
use App\Models\Wms\WarehouseTask;
use App\Services\Webhooks\WebhookDispatcher;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Inbound flow: receipt (ASN) → receive lines into the receiving dock →
 * close → put-away tasks to suggested bins → confirm put-away.
 */
class ReceivingService
{
    public function __construct(private StockService $stock, private WebhookDispatcher $webhooks)
    {
    }

    /**
     * @param  array{warehouse_id: int, supplier_name?: string|null, expected_at?: string|null, external_id?: string|null, source?: string, notes?: string|null, blind?: bool, lines: list<array{item_id: int, expected_qty: float, lot_no?: string|null, expiry_date?: string|null}>}  $data
     */
    public function create(array $data, ?int $userId = null): Receipt
    {
        return DB::transaction(function () use ($data, $userId) {
            $receipt = new Receipt([
                'warehouse_id' => $data['warehouse_id'],
                'supplier_name' => $data['supplier_name'] ?? null,
                'supplier_document' => $data['supplier_document'] ?? null,
                'expected_at' => $data['expected_at'] ?? null,
                'external_id' => $data['external_id'] ?? null,
                'source' => $data['source'] ?? 'manual',
                'notes' => $data['notes'] ?? null,
                'blind' => (bool) ($data['blind'] ?? false),
                'created_by' => $userId,
            ]);
            $receipt->number = $this->nextNumber();
            $receipt->save();

            foreach ($data['lines'] as $line) {
                $receipt->lines()->create([
                    'item_id' => $line['item_id'],
                    'expected_qty' => (float) ($line['expected_qty'] ?? 0),
                    'lot_no' => $line['lot_no'] ?? null,
                    'expiry_date' => $line['expiry_date'] ?? null,
                ]);
            }

            return $receipt;
        });
    }

    /** Book received quantity of one line into the receiving dock (or damaged bin). */
    public function receiveLine(ReceiptLine $line, float $qty, float $damaged = 0, ?string $lotNo = null, ?string $expiry = null, ?int $userId = null): ReceiptLine
    {
        $line->loadMissing(['receipt.tenant', 'item']);
        $receipt = $line->receipt;
        if (! $receipt->isOpen()) {
            throw new StockException(__('Qəbul sənədi artıq bağlanıb.'), 'receipt_closed');
        }
        if ($qty < 0 || $damaged < 0 || $qty + $damaged <= 0) {
            throw new StockException(__('Qəbul miqdarı müsbət olmalıdır.'), 'invalid_qty');
        }

        $tolerance = (float) $receipt->tenant->setting('wms.over_receipt_tolerance_pct', 10);
        $total = $line->received_qty + $line->damaged_qty + $qty + $damaged;
        if (! $receipt->blind && $line->expected_qty > 0 && $total > $line->expected_qty * (1 + $tolerance / 100) + 1e-9) {
            throw new StockException(__('Gözləniləndən çox qəbul (:t / :e, tolerans :p%).', ['t' => $total, 'e' => $line->expected_qty, 'p' => $tolerance]), 'over_receipt');
        }

        $item = $line->item;
        $lotNo ??= $line->lot_no;
        if (($item->track_lots || $item->track_expiry) && blank($lotNo)) {
            throw new StockException(__('":i" üçün partiya nömrəsi tələb olunur.', ['i' => $item->name]), 'lot_required');
        }
        if ($item->track_expiry && blank($expiry ?? $line->expiry_date?->toDateString())) {
            throw new StockException(__('":i" üçün son istifadə tarixi tələb olunur.', ['i' => $item->name]), 'expiry_required');
        }

        return DB::transaction(function () use ($line, $receipt, $item, $qty, $damaged, $lotNo, $expiry, $userId) {
            $lot = $this->stock->lot($item, $lotNo, $expiry ?? $line->expiry_date?->toDateString());

            if ($qty > 0) {
                $this->stock->receive($item, $this->stock->systemLocation($receipt->warehouse_id, 'receiving'), $qty, $lot, 'receipt', $receipt, ['user_id' => $userId]);
            }
            if ($damaged > 0) {
                $this->stock->receive($item, $this->stock->systemLocation($receipt->warehouse_id, 'damaged'), $damaged, $lot, 'receipt', $receipt, ['user_id' => $userId, 'status' => 'damaged', 'note' => 'damaged on receipt']);
            }

            $line->forceFill([
                'received_qty' => round($line->received_qty + $qty, 3),
                'damaged_qty' => round($line->damaged_qty + $damaged, 3),
                'lot_no' => $lotNo,
                'expiry_date' => $lot?->expiry_date ?? $line->expiry_date,
            ])->save();

            if ($receipt->status === 'expected') {
                $receipt->forceFill(['status' => 'receiving'])->save();
            }

            return $line;
        });
    }

    /** Finish receiving: generate put-away tasks and notify the ERP. */
    public function close(Receipt $receipt, ?int $userId = null): Receipt
    {
        if (! $receipt->isOpen()) {
            return $receipt;
        }

        return DB::transaction(function () use ($receipt, $userId) {
            $receiving = $this->stock->systemLocation($receipt->warehouse_id, 'receiving');

            foreach ($receipt->lines()->with('item')->get() as $line) {
                if ($line->received_qty <= 0) {
                    continue;
                }
                $lot = $line->lot_no ? $this->stock->lot($line->item, $line->lot_no) : null;
                WarehouseTask::query()->create([
                    'warehouse_id' => $receipt->warehouse_id,
                    'type' => 'putaway',
                    'item_id' => $line->item_id,
                    'lot_id' => $lot?->id,
                    'from_location_id' => $receiving->id,
                    'to_location_id' => $this->suggestLocation($receipt->warehouse_id, $line->item)?->id,
                    'quantity' => $line->received_qty,
                    'receipt_id' => $receipt->id,
                ]);
            }

            $receipt->forceFill(['status' => 'received', 'received_at' => now()])->save();

            $this->webhooks->dispatch('receipt.completed', [
                'number' => $receipt->number,
                'source' => $receipt->source,
                'external_id' => $receipt->external_id,
                'supplier_name' => $receipt->supplier_name,
                'received_at' => $receipt->received_at->toIso8601String(),
                'lines' => $receipt->lines()->with('item')->get()->map(fn (ReceiptLine $l) => [
                    'sku' => $l->item->sku, 'item_external_id' => $l->item->external_id,
                    'expected_qty' => $l->expected_qty, 'received_qty' => $l->received_qty, 'damaged_qty' => $l->damaged_qty,
                    'lot_no' => $l->lot_no, 'expiry_date' => $l->expiry_date?->toDateString(),
                ])->all(),
            ]);

            return $receipt;
        });
    }

    /**
     * Directed put-away: the item's fixed pick face, then a bin already
     * holding the item, then the nearest empty storage bin.
     */
    public function suggestLocation(int $warehouseId, Item $item): ?Location
    {
        $face = LocationItem::query()->where('item_id', $item->id)
            ->whereHas('location', fn ($q) => $q->where('warehouse_id', $warehouseId)->where('is_active', true))
            ->with('location')->get()
            ->first(fn (LocationItem $li) => $li->max_qty <= 0
                || (float) StockLevel::query()->where('location_id', $li->location_id)->where('item_id', $item->id)->sum('quantity') < $li->max_qty);
        if ($face) {
            return $face->location;
        }

        $same = Location::query()->where('warehouse_id', $warehouseId)->where('is_active', true)->whereIn('type', ['storage', 'pick'])
            ->whereHas('stock', fn ($q) => $q->where('item_id', $item->id)->where('quantity', '>', 0))
            ->orderBy('walk_sequence')->orderBy('code')->first();
        if ($same) {
            return $same;
        }

        return Location::query()->where('warehouse_id', $warehouseId)->where('is_active', true)->where('type', 'storage')
            ->whereDoesntHave('stock', fn ($q) => $q->where('quantity', '>', 0))
            ->orderBy('walk_sequence')->orderBy('code')->first();
    }

    /** Confirm a put-away (or replenish / move) task; the operator may override the bin. */
    public function confirmMoveTask(WarehouseTask $task, ?Location $to, ?float $qty, ?int $userId, ?string $clientUuid = null): WarehouseTask
    {
        if (! $task->isOpen()) {
            return $task; // idempotent re-submit
        }
        $task->loadMissing(['item', 'lot', 'fromLocation', 'toLocation']);
        $to ??= $task->toLocation;
        if ($to === null) {
            throw new StockException(__('Hədəf yer seçilməyib.'), 'location_required');
        }
        if ($to->warehouse_id !== $task->warehouse_id) {
            throw new StockException(__('Yer bu anbara aid deyil.'), 'wrong_warehouse');
        }
        $qty ??= $task->quantity - $task->done_qty;

        return DB::transaction(function () use ($task, $to, $qty, $userId, $clientUuid) {
            $this->stock->move($task->item, $task->fromLocation, $to, $qty, $task->lot, $task->type === 'putaway' ? 'putaway' : $task->type, $task, [
                'user_id' => $userId,
                'consume_reserved' => $task->type === 'replenish',
            ]);

            $done = round($task->done_qty + $qty, 3);
            $task->forceFill([
                'done_qty' => $done,
                'to_location_id' => $to->id,
                'status' => $done + 1e-9 >= $task->quantity ? 'done' : 'in_progress',
                'completed_by' => $userId,
                'completed_at' => $done + 1e-9 >= $task->quantity ? now() : null,
                'client_uuid' => $clientUuid ?? $task->client_uuid,
            ])->save();

            if ($task->receipt_id && ! WarehouseTask::query()->where('receipt_id', $task->receipt_id)->whereIn('status', ['open', 'in_progress'])->exists()) {
                Receipt::query()->whereKey($task->receipt_id)->where('status', 'received')->update(['status' => 'closed']);
            }

            return $task;
        });
    }

    private function nextNumber(): string
    {
        do {
            $number = 'GR-'.now()->format('ymd').'-'.Str::upper(Str::random(4));
        } while (Receipt::query()->where('number', $number)->exists());

        return $number;
    }
}
