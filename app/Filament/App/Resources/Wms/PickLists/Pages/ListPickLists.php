<?php

namespace App\Filament\App\Resources\Wms\PickLists\Pages;

use App\Enums\TripStatus;
use App\Filament\App\Resources\Wms\PickLists\PickListResource;
use App\Models\Trip;
use App\Models\Wms\PickList;
use App\Services\Wms\PickingService;
use App\Services\Wms\StockException;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ListRecords;
use Filament\Support\Icons\Heroicon;

class ListPickLists extends ListRecords
{
    protected static string $resource = PickListResource::class;

    protected function getHeaderActions(): array
    {
        return [
            Action::make('fromTrip')->label(__('Reysdən yığım vərəqi yarat'))->icon(Heroicon::OutlinedPlus)
                ->visible(fn () => PickListResource::canPermission('manage'))
                ->schema([
                    Select::make('trip_id')->label(__('Reys'))->required()->searchable()
                        ->options(fn () => Trip::query()
                            ->whereIn('status', [TripStatus::Draft->value, TripStatus::Ready->value])
                            ->whereNotIn('id', PickList::query()->whereNotNull('trip_id')->whereNot('status', 'cancelled')->select('trip_id'))
                            ->with('driver')->orderBy('planned_date')->orderBy('number')->get()
                            ->mapWithKeys(fn (Trip $t) => [$t->id => $t->number.' · '.$t->planned_date->format('d.m.Y').' · '.($t->driver?->name ?? '—')])),
                ])
                ->action(function (array $data) {
                    try {
                        $list = app(PickingService::class)->createForTrip(Trip::query()->findOrFail($data['trip_id']), auth()->id());
                    } catch (StockException $e) {
                        Notification::make()->danger()->title($e->getMessage())->send();

                        return;
                    }

                    $short = $list->tasks()->where('status', 'short')->count();
                    Notification::make()
                        ->title(__('Yığım vərəqi :n yaradıldı', ['n' => $list->number]))
                        ->body($short ? __(':s sətir üçün stok çatışmır', ['s' => $short]) : null)
                        ->{$short ? 'warning' : 'success'}()
                        ->send();

                    $this->redirect(PickListResource::getUrl('view', ['record' => $list]));
                }),
        ];
    }
}
