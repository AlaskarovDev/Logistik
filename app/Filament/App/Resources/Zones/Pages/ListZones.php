<?php

namespace App\Filament\App\Resources\Zones\Pages;

use App\Filament\App\Resources\Zones\ZoneResource;
use Filament\Actions\Action;
use Filament\Actions\CreateAction;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ListRecords;
use Filament\Support\Icons\Heroicon;

class ListZones extends ListRecords
{
    protected static string $resource = ZoneResource::class;

    protected function getHeaderActions(): array
    {
        return [
            Action::make('reassign')->label(__('Müştəriləri zonalara yenidən böl'))
                ->icon(Heroicon::OutlinedArrowPath)->color('gray')
                ->visible(fn () => ZoneResource::canPermission('update'))
                ->requiresConfirmation()
                ->action(fn () => Notification::make()->success()
                    ->title(__(':n müştərinin zonası yeniləndi', ['n' => ZoneResource::reassignCustomers()]))->send()),
            Action::make('wizard')->label(__('Zona bölgüsü (xəritə)'))->icon(Heroicon::OutlinedMap)
                ->url(\App\Filament\App\Pages\ZoneDivision::getUrl()),
            CreateAction::make(),
        ];
    }
}
