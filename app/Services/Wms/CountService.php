<?php

namespace App\Services\Wms;

use App\Enums\ReasonKind;
use App\Models\Item;
use App\Models\Reason;
use App\Models\Wms\CountLine;
use App\Models\Wms\CountSession;
use App\Models\Wms\Location;
use App\Models\Wms\StockLevel;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Cycle / full counts. Expected quantities are snapshotted when the session
 * opens; blind counts hide them from the counter. Completing the session
 * books the differences as "count" movements.
 */
class CountService
{
    public function __construct(private StockService $stock)
    {
    }

    /** @param  list<int>|null  $locationIds  null = every active bin of the warehouse */
    public function open(int $warehouseId, ?array $locationIds, bool $blind = true, ?int $userId = null, ?string $notes = null): CountSession
    {
        return DB::transaction(function () use ($warehouseId, $locationIds, $blind, $userId, $notes) {
            $session = new CountSession(['warehouse_id' => $warehouseId, 'blind' => $blind, 'created_by' => $userId, 'notes' => $notes]);
            $session->number = 'CNT-'.now()->format('ymd').'-'.Str::upper(Str::random(4));
            $session->save();

            $locations = Location::query()->where('warehouse_id', $warehouseId)->where('is_active', true)
                ->when($locationIds !== null, fn ($q) => $q->whereIn('id', $locationIds))->pluck('id');

            StockLevel::query()->whereIn('location_id', $locations)->where('status', 'available')->where('quantity', '>', 0)
                ->orderBy('location_id')->orderBy('item_id')->get()
                ->each(fn (StockLevel $level) => $session->lines()->create([
                    'location_id' => $level->location_id,
                    'item_id' => $level->item_id,
                    'lot_id' => $level->lot_id,
                    'expected_qty' => $level->quantity,
                ]));

            $session->forceFill(['status' => 'counting'])->save();

            return $session;
        });
    }

    /** Record a count; unknown item/bin combinations add a new line (found stock). */
    public function count(CountSession $session, Location $location, Item $item, float $qty, ?int $lotId, ?int $userId): CountLine
    {
        if ($session->status !== 'counting') {
            throw new StockException(__('Sayım sessiyası açıq deyil.'), 'session_closed');
        }
        if ($qty < 0) {
            throw new StockException(__('Miqdar mənfi ola bilməz.'), 'invalid_qty');
        }

        $line = $session->lines()->where('location_id', $location->id)->where('item_id', $item->id)->where('lot_id', $lotId)->first()
            ?? $session->lines()->create(['location_id' => $location->id, 'item_id' => $item->id, 'lot_id' => $lotId, 'expected_qty' => 0]);

        $line->forceFill(['counted_qty' => round($qty, 3), 'counted_by' => $userId, 'counted_at' => now()])->save();

        return $line;
    }

    /** Post differences. Uncounted lines are left untouched unless $zeroUncounted. */
    public function complete(CountSession $session, ?int $userId = null, bool $zeroUncounted = false): int
    {
        if ($session->status !== 'counting') {
            throw new StockException(__('Sayım sessiyası açıq deyil.'), 'session_closed');
        }

        return DB::transaction(function () use ($session, $userId, $zeroUncounted) {
            $reasonId = Reason::query()->ofKind(ReasonKind::StockAdjustment)->where('code', 'COUNT')->value('id');
            $adjusted = 0;

            foreach ($session->lines()->with(['item', 'lot', 'location'])->get() as $line) {
                $counted = $line->counted_qty ?? ($zeroUncounted ? 0.0 : null);
                if ($counted === null) {
                    continue;
                }
                $movement = $this->stock->setQuantity($line->item, $line->location, $line->lot, $counted, 'count', $session, [
                    'user_id' => $userId, 'reason_id' => $reasonId, 'note' => $session->number,
                ]);
                $adjusted += $movement ? 1 : 0;
            }

            $session->forceFill(['status' => 'completed', 'completed_at' => now()])->save();

            return $adjusted;
        });
    }
}
