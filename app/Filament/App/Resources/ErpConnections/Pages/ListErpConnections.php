<?php

namespace App\Filament\App\Resources\ErpConnections\Pages;

use App\Filament\App\Resources\ErpConnections\ErpConnectionResource;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;

class ListErpConnections extends ListRecords
{
    protected static string $resource = ErpConnectionResource::class;

    protected function getHeaderActions(): array
    {
        return [CreateAction::make()];
    }
}
