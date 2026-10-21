<?php

namespace App\Filament\App\Resources\Trips\Pages;

use App\Filament\App\Resources\Trips\TripResource;
use App\Services\Routing\PlanningService;
use Filament\Resources\Pages\EditRecord;

class EditTrip extends EditRecord
{
    protected static string $resource = TripResource::class;

    protected function afterSave(): void
    {
        // Driver shift / date changes move the ETAs.
        app(PlanningService::class)->recalculate($this->record);
    }

    protected function getRedirectUrl(): string
    {
        return TripResource::getUrl('view', ['record' => $this->record]);
    }
}
