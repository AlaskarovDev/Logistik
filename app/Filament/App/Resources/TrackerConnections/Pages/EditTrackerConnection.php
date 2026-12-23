<?php

namespace App\Filament\App\Resources\TrackerConnections\Pages;

use App\Filament\App\Resources\TrackerConnections\TrackerConnectionResource;
use Filament\Resources\Pages\EditRecord;

class EditTrackerConnection extends EditRecord
{
    protected static string $resource = TrackerConnectionResource::class;

    protected function mutateFormDataBeforeFill(array $data): array
    {
        $data['settings'] = $this->record->settings ?? [];
        unset($data['settings']['secret']); // never sent back to the browser

        return $data;
    }

    protected function mutateFormDataBeforeSave(array $data): array
    {
        return TrackerConnectionResource::mergeSettings($data, $this->record);
    }
}
