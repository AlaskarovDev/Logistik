<?php

namespace App\Filament\App\Resources\Regions\Pages;

use App\Filament\App\Resources\Regions\RegionResource;
use Filament\Resources\Pages\CreateRecord;

class CreateRegion extends CreateRecord
{
    protected static string $resource = RegionResource::class;

    protected function afterCreate(): void
    {
        RegionResource::syncUsers($this->record, $this->form->getRawState());
    }
}
