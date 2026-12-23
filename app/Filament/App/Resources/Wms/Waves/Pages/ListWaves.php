<?php

namespace App\Filament\App\Resources\Wms\Waves\Pages;

use App\Enums\TripStatus;
use App\Filament\App\Resources\Wms\Waves\WaveResource;
use App\Models\Trip;
use App\Models\Wms\PickList;
use App\Services\Wms\StockException;
use App\Services\Wms\WaveService;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ListRecords;
use Filament\Support\Icons\Heroicon;

class ListWaves extends ListRecords
{
    protected static string $resource = WaveResource::class;

    protected function getHeaderActions(): array
    {
        return [
            Action::make('createWave')->label(__('Dalğa yarat'))->icon(Heroicon::OutlinedPlus)
                ->visible(fn () => WaveResource::canPermission('manage'))
                ->modalDescription(__('Seçilən reyslərin malları anbarda bir gedişə yığılır. Yığım vərəqi olmayan reys üçün vərəq avtomatik yaranır.'))
                ->schema([
                    Select::make('trips')->label(__('Reyslər'))->multiple()->required()->minItems(2)->maxItems(30)->searchable()
                        ->options(fn () => Trip::query()->with('vehicle')
                            ->whereIn('status', [TripStatus::Draft->value, TripStatus::Ready->value])->whereNotNull('warehouse_id')
                            ->whereNotIn('id', PickList::query()->whereNotNull('trip_id')->whereNot('status', 'cancelled')
                                ->where(fn ($q) => $q->whereNotNull('wave_id')->orWhereNot('status', 'open'))->select('trip_id'))
                            ->orderBy('planned_date')->orderBy('number')->limit(300)->get()
                            ->mapWithKeys(fn (Trip $t) => [$t->id => $t->number.' · '.$t->planned_date->format('d.m.Y').' · '.($t->vehicle?->plate ?? '—')])),
                ])
                ->action(function (array $data) {
                    try {
                        $wave = app(WaveService::class)->create(array_map('intval', $data['trips']), auth()->id());
                    } catch (StockException $e) {
                        Notification::make()->danger()->title($e->getMessage())->send();

                        return;
                    }
                    $this->redirect(WaveResource::getUrl('view', ['record' => $wave]));
                }),
        ];
    }
}
