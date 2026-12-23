<?php

namespace App\Filament\App\Resources\TrackerConnections\Pages;

use App\Filament\App\Resources\TrackerConnections\TrackerConnectionResource;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;

class ListTrackerConnections extends ListRecords
{
    protected static string $resource = TrackerConnectionResource::class;

    protected function getHeaderActions(): array
    {
        return [CreateAction::make()];
    }
}
