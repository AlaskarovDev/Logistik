<?php

namespace App\Services\Wms;

use App\Models\Trip;
use App\Models\Wms\PickList;
use App\Models\Wms\WarehouseTask;
use App\Models\Wms\Wave;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/** Wave picking: one walk through the warehouse for several trips, sorted per trip afterwards. */
class WaveService
{
    public function __construct(private PickingService $picking)
    {
    }

    /** @param  list<int>  $tripIds */
    public function create(array $tripIds, ?int $userId = null): Wave
    {
        return DB::transaction(function () use ($tripIds, $userId) {
            $trips = Trip::query()->whereIn('id', $tripIds)->orderBy('planned_start_at')->orderBy('id')->get();
            if ($trips->count() < 2) {
                throw new StockException(__('Dalğa üçün ən azı iki reys seçin.'), 'too_few');
            }
            if ($trips->pluck('warehouse_id')->unique()->count() > 1) {
                throw new StockException(__('Dalğadakı reyslər eyni anbardan olmalıdır.'), 'warehouses');
            }

            // The trip that leaves first gets the stock first when there is not enough for all.
            $lists = $trips->map(function (Trip $trip) use ($userId) {
                $list = PickList::query()->where('trip_id', $trip->id)->whereNot('status', 'cancelled')->first()
                    ?? $this->picking->createForTrip($trip, $userId);
                if ($list->wave_id !== null || $list->status !== 'open') {
                    throw new StockException(__(':n yığım vərəqi artıq dalğadadır və ya yığılmağa başlayıb.', ['n' => $list->number]), 'busy');
                }

                return $list;
            });

            $wave = Wave::query()->create(['warehouse_id' => $trips->first()->warehouse_id, 'number' => $this->nextNumber(), 'created_by' => $userId]);
            PickList::query()->whereIn('id', $lists->pluck('id'))->update(['wave_id' => $wave->id]);

            return $wave;
        });
    }

    /** One row per bin, item and lot in walk order, with the share of every trip. */
    public function view(Wave $wave): Collection
    {
        return $this->tasks($wave)->with(['fromLocation', 'item', 'lot', 'pickList.trip.vehicle'])->get()
            ->sortBy(fn (WarehouseTask $t) => [$t->fromLocation?->walk_sequence ?? PHP_INT_MAX, $t->fromLocation?->code ?? 'zzz', $t->item_id, $t->id])
            ->groupBy(fn (WarehouseTask $t) => self::key($t))
            ->map(fn (Collection $tasks, string $key) => [
                'key' => $key,
                'location' => $tasks->first()->fromLocation,
                'item' => $tasks->first()->item,
                'lot' => $tasks->first()->lot,
                'qty' => round($tasks->sum('quantity'), 3),
                'done' => round($tasks->sum('done_qty'), 3),
                'open' => $tasks->contains(fn (WarehouseTask $t) => $t->isOpen()),
                'split' => $tasks->groupBy('pick_list_id')->map(fn (Collection $own) => [
                    'trip' => $own->first()->pickList?->trip?->number,
                    'plate' => $own->first()->pickList?->trip?->vehicle?->plate,
                    'qty' => round($own->sum('quantity'), 3),
                ])->values(),
            ])->values();
    }

    /** The picked quantity goes to the trips in order of departure; what is missing is short for the last ones. */
    public function pick(Wave $wave, string $key, float $qty, ?int $userId = null): void
    {
        DB::transaction(function () use ($wave, $key, $qty, $userId) {
            $tasks = $this->tasks($wave)->with('pickList.trip')->whereIn('status', ['open', 'in_progress'])->lockForUpdate()->get()
                ->filter(fn (WarehouseTask $t) => self::key($t) === $key)
                ->sortBy(fn (WarehouseTask $t) => [$t->pickList?->trip?->planned_start_at?->getTimestamp() ?? PHP_INT_MAX, $t->pick_list_id, $t->sequence]);
            $open = round($tasks->sum(fn (WarehouseTask $t) => $t->quantity - $t->done_qty), 3);
            if ($qty < 0 || $qty > $open + 1e-9) {
                throw new StockException(__('Miqdar 0 ilə :q arasında olmalıdır.', ['q' => $open]), 'invalid_qty');
            }
            foreach ($tasks as $task) {
                $take = round(min($qty, $task->quantity - $task->done_qty), 3);
                $this->picking->confirmPick($task, $take, $userId);
                $qty = round($qty - $take, 3);
            }
        });
    }

    private function tasks(Wave $wave)
    {
        return WarehouseTask::query()->where('type', 'pick')->whereNot('status', 'cancelled')
            ->whereIn('pick_list_id', PickList::query()->where('wave_id', $wave->id)->whereNot('status', 'cancelled')->select('id'));
    }

    private static function key(WarehouseTask $task): string
    {
        return ($task->from_location_id ?? 0).'-'.$task->item_id.'-'.($task->lot_id ?? 0);
    }

    private function nextNumber(): string
    {
        $prefix = 'DG-'.now()->format('ymd').'-';
        $last = Wave::query()->where('number', 'like', $prefix.'%')->lockForUpdate()->orderByDesc('id')->value('number');

        return $prefix.str_pad((string) ((int) substr((string) $last, strlen($prefix)) + 1), 2, '0', STR_PAD_LEFT);
    }
}
