<?php

namespace App\Filament\App\Resources\FuelLogs\Pages;

use App\Filament\App\Resources\FuelLogs\FuelLogResource;
use Filament\Resources\Pages\CreateRecord;

class CreateFuelLog extends CreateRecord
{
    protected static string $resource = FuelLogResource::class;

    protected function afterCreate(): void
    {
        app(\App\Services\Fleet\FleetService::class)->updateOdometer($this->record->vehicle, $this->record->odometer_km);
    }
}
