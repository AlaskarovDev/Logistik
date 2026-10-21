<?php

namespace App\Filament\App\Resources\Wms\Locations\Pages;

use App\Filament\App\Resources\Wms\Locations\LocationResource;
use App\Models\Warehouse;
use Filament\Actions\Action;
use Filament\Actions\CreateAction;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ListRecords;
use Filament\Support\Icons\Heroicon;

class ListLocations extends ListRecords
{
    protected static string $resource = LocationResource::class;

    protected function getHeaderActions(): array
    {
        return [
            Action::make('generate')->label(__('Toplu yarat'))->icon(Heroicon::OutlinedSquaresPlus)->color('gray')
                ->visible(fn () => LocationResource::canPermission('create'))
                ->schema([
                    Select::make('warehouse_id')->label(__('Anbar'))->required()
                        ->options(fn () => Warehouse::query()->orderBy('name')->pluck('name', 'id')),
                    TextInput::make('prefix')->label(__('Prefiks / zona'))->maxLength(10)->default('')
                        ->helperText(__('Məs: "Z1-" → Z1-A-01-1')),
                    TextInput::make('aisles')->label(__('Sıralar'))->required()->default('A-C')
                        ->helperText(__('A-C, 1-5 və ya A,C,F')),
                    TextInput::make('racks')->label(__('Hər sırada rəf sayı'))->numeric()->required()->default(10)->minValue(1)->maxValue(200),
                    TextInput::make('levels')->label(__('Mərtəbə sayı'))->numeric()->required()->default(3)->minValue(1)->maxValue(20),
                    Select::make('type')->label(__('Növ'))->options(LocationResource::typeOptions())->default('storage')->required(),
                    TextInput::make('start')->label(__('Başlanğıc yol ardıcıllığı'))->numeric()->default(0)->minValue(0),
                ])
                ->action(function (array $data) {
                    $result = LocationResource::generate(
                        (int) $data['warehouse_id'], (string) ($data['prefix'] ?? ''), (string) $data['aisles'],
                        (int) $data['racks'], (int) $data['levels'], $data['type'], (int) ($data['start'] ?? 0),
                    );
                    Notification::make()->success()
                        ->title(__(':c yer yaradıldı, :s mövcud olduğu üçün keçildi', ['c' => $result['created'], 's' => $result['skipped']]))
                        ->send();
                }),
            CreateAction::make(),
        ];
    }
}
