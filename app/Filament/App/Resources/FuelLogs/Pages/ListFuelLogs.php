<?php

namespace App\Filament\App\Resources\FuelLogs\Pages;

use App\Filament\App\Resources\FuelLogs\FuelLogResource;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;

class ListFuelLogs extends ListRecords
{
    protected static string $resource = FuelLogResource::class;

    protected function getHeaderActions(): array
    {
        return [CreateAction::make()];
    }
}
