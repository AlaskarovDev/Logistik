<?php

namespace App\Filament\App\Resources\Zones\Pages;

use App\Filament\App\Resources\Zones\ZoneResource;
use Filament\Resources\Pages\CreateRecord;

class CreateZone extends CreateRecord
{
    protected static string $resource = ZoneResource::class;

    protected function afterCreate(): void
    {
        ZoneResource::reassignCustomers();
    }
}
