<?php

namespace App\Filament\App\Resources\VehicleDocuments\Pages;

use App\Filament\App\Resources\VehicleDocuments\VehicleDocumentResource;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;

class ListVehicleDocuments extends ListRecords
{
    protected static string $resource = VehicleDocumentResource::class;

    protected function getHeaderActions(): array
    {
        return [CreateAction::make()];
    }
}
