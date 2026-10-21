<?php

namespace App\Filament\App\Resources\Zones\Pages;

use App\Filament\App\Resources\Zones\ZoneResource;
use Filament\Resources\Pages\EditRecord;

class EditZone extends EditRecord
{
    protected static string $resource = ZoneResource::class;

    protected function afterSave(): void
    {
        if ($this->record->wasChanged(['polygon', 'priority', 'is_active'])) {
            ZoneResource::reassignCustomers();
        }
    }
}
