<?php

namespace App\Filament\App\Resources\VehicleModels\Pages;

use App\Filament\App\Resources\VehicleModels\VehicleModelResource;
use Filament\Resources\Pages\CreateRecord;

class CreateVehicleModel extends CreateRecord
{
    protected static string $resource = VehicleModelResource::class;

    /** Straight to the edit page: the cargo space is marked on the saved photo. */
    protected function getRedirectUrl(): string
    {
        return static::getResource()::getUrl('edit', ['record' => $this->getRecord()]);
    }
}
