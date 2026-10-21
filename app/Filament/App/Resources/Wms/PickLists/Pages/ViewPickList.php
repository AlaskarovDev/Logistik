<?php

namespace App\Filament\App\Resources\Wms\PickLists\Pages;

use App\Enums\OrderStatus;
use App\Filament\App\Resources\Wms\PickLists\PickListResource;
use App\Models\Order;
use App\Models\Wms\PickList;
use App\Models\Wms\WarehouseTask;
use App\Services\Wms\PickingService;
use App\Services\Wms\StockException;
use Filament\Actions\Action;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ViewRecord;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

/**
 * Batch picking screen: one row per bin + item (walk order) with the total
 * to pick and the split per stop (sort-to-order), then loading per order.
 *
 * @property PickList $record
 */
class ViewPickList extends ViewRecord
{
    protected static string $resource = PickListResource::class;

    protected string $view = 'filament.app.wms.pick-list';

    public function getTitle(): string
    {
        return __('Yığım vərəqi').' '.$this->record->number;
    }

    /** @return Collection<int, array> */
    public function groups(): Collection
    {
        return app(PickingService::class)->batchView($this->record)
            ->map(fn (array $group) => $group + ['key' => ($group['location']?->id ?? 0).'-'.$group['item']->id.'-'.($group['lot']?->id ?? 0)]);
    }

    /** @return Collection<int, Order> */
    public function orders(): Collection
    {
        return Order::query()->with(['customer', 'tripStop'])->where('trip_id', $this->record->trip_id)->get()
            ->sortBy(fn (Order $order) => [$order->tripStop?->sequence ?? 0, $order->id])->values();
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('loadAll')->label(__('Hamısını yüklə'))->icon(Heroicon::OutlinedTruck)->color('success')
                ->visible(fn () => $this->record->status === 'picked' && Gate::allows('picking.execute'))
                ->requiresConfirmation()
                ->action(fn () => $this->attempt(fn (PickingService $p) => $p->loadAll($this->record, auth()->id()), __('Bütün sifarişlər yükləndi'))),
            Action::make('print')->label(__('Çap'))->icon(Heroicon::OutlinedPrinter)->color('gray')
                ->alpineClickHandler('window.print()'),
            Action::make('cancelList')->label(__('Ləğv et'))->icon(Heroicon::OutlinedXCircle)->color('danger')
                ->visible(fn () => in_array($this->record->status, ['open', 'in_progress', 'picked'], true) && Gate::allows('picking.manage'))
                ->requiresConfirmation()
                ->modalDescription(__('Rezervlər buraxılacaq, yığılmış mallar üçün geri yerləşdirmə tapşırıqları yaradılacaq.'))
                ->action(fn () => $this->attempt(fn (PickingService $p) => $p->cancel($this->record, auth()->id()), __('Yığım vərəqi ləğv edildi'))),
        ];
    }

    /** Pick a bin+item group; a lower quantity than requested is a short pick. */
    public function pickGroupAction(): Action
    {
        return Action::make('pickGroup')->label(__('Yığıldı'))->icon(Heroicon::OutlinedCheck)->color('success')->size('sm')
            ->visible(fn () => Gate::allows('picking.execute'))
            ->schema([
                TextInput::make('qty')->label(__('Yığılan miqdar'))->numeric()->required()->minValue(0),
            ])
            ->fillForm(fn (array $arguments) => [
                'qty' => round($this->openTasks($arguments['key'] ?? '')->sum(fn ($t) => $t->quantity - $t->done_qty), 3),
            ])
            ->action(function (array $data, array $arguments) {
                $this->attempt(function (PickingService $picking) use ($data, $arguments) {
                    DB::transaction(function () use ($picking, $data, $arguments) {
                        $left = (float) $data['qty'];
                        foreach ($this->openTasks($arguments['key'] ?? '') as $task) {
                            $remaining = round($task->quantity - $task->done_qty, 3);
                            $take = round(min($left, $remaining), 3);
                            $picking->confirmPick($task, $take, auth()->id());
                            $left = round($left - $take, 3);
                        }
                    });
                }, __('Yığım qeydə alındı'));
            });
    }

    public function loadOrderAction(): Action
    {
        return Action::make('loadOrder')->label(__('Yüklə'))->icon(Heroicon::OutlinedTruck)->size('sm')
            ->visible(fn () => Gate::allows('picking.execute'))
            ->action(fn (array $arguments) => $this->attempt(
                fn (PickingService $p) => $p->loadOrder($this->record, Order::query()->findOrFail($arguments['order']), auth()->id()),
                __('Sifariş yükləndi'),
            ));
    }

    /** @return Collection<int, WarehouseTask> open pick tasks of one group, in sequence */
    private function openTasks(string $key): Collection
    {
        [$locationId, $itemId, $lotId] = array_map('intval', explode('-', $key) + [0, 0, 0]);

        return WarehouseTask::query()->where('pick_list_id', $this->record->id)->where('type', 'pick')
            ->whereIn('status', ['open', 'in_progress'])
            ->where('from_location_id', $locationId ?: null)->where('item_id', $itemId)->where('lot_id', $lotId ?: null)
            ->orderBy('sequence')->orderBy('id')->get();
    }

    private function attempt(callable $callback, string $success): void
    {
        try {
            $callback(app(PickingService::class));
            Notification::make()->success()->title($success)->send();
        } catch (StockException $e) {
            Notification::make()->danger()->title($e->getMessage())->send();
        }
        $this->record->refresh();
    }

    public function orderLoadable(Order $order): bool
    {
        return $order->status === OrderStatus::Picked;
    }
}
