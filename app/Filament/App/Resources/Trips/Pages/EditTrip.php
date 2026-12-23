<?php

namespace App\Filament\App\Resources\Trips\Pages;

use App\Filament\App\Resources\Trips\TripResource;
use App\Services\Routing\PlanningService;
use App\Enums\TripStatus;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\EditRecord;

class EditTrip extends EditRecord
{
    protected static string $resource = TripResource::class;

    /** A ready trip is already approved: a change must keep it fit for dispatch. */
    protected function mutateFormDataBeforeSave(array $data): array
    {
        if ($this->record->status === TripStatus::Ready) {
            $probe = (clone $this->record)->fill($data);
            if ($issues = app(PlanningService::class)->readinessIssues($probe)) {
                Notification::make()->danger()->title(__('Dəyişiklik saxlanılmadı'))->body(implode(' ', $issues))->send();
                $this->halt();
            }
        }

        return $data;
    }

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
