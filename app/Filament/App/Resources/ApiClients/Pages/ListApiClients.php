<?php

namespace App\Filament\App\Resources\ApiClients\Pages;

use App\Filament\App\Resources\ApiClients\ApiClientResource;
use Filament\Actions\Action;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;
use Filament\Support\Icons\Heroicon;

class ListApiClients extends ListRecords
{
    protected static string $resource = ApiClientResource::class;

    protected function getHeaderActions(): array
    {
        return [
            Action::make('docs')->label(__('API sənədləri'))->icon(Heroicon::OutlinedBookOpen)->color('gray')
                ->url(url('/docs/api'), shouldOpenInNewTab: true),
            CreateAction::make(),
        ];
    }
}
