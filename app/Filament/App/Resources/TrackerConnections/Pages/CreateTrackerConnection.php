<?php

namespace App\Filament\App\Resources\TrackerConnections\Pages;

use App\Filament\App\Resources\TrackerConnections\TrackerConnectionResource;
use Filament\Resources\Pages\CreateRecord;

class CreateTrackerConnection extends CreateRecord
{
    protected static string $resource = TrackerConnectionResource::class;

    protected function mutateFormDataBeforeCreate(array $data): array
    {
        return TrackerConnectionResource::mergeSettings($data);
    }
}
