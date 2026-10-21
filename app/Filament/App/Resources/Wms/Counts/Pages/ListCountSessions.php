<?php

namespace App\Filament\App\Resources\Wms\Counts\Pages;

use App\Filament\App\Resources\Wms\Counts\CountSessionResource;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;

class ListCountSessions extends ListRecords
{
    protected static string $resource = CountSessionResource::class;

    protected function getHeaderActions(): array
    {
        return [CreateAction::make()];
    }
}
