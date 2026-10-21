<?php

namespace App\Filament\App\Resources\Drivers\Pages;

use App\Filament\App\Resources\Drivers\DriverResource;
use App\Models\Driver;
use App\Services\DriverAccountService;
use Filament\Actions\DeleteAction;
use Filament\Resources\Pages\EditRecord;
use Illuminate\Database\Eloquent\Model;

class EditDriver extends EditRecord
{
    protected static string $resource = DriverResource::class;

    protected function getHeaderActions(): array
    {
        return [
            DeleteAction::make()
                ->after(fn (Driver $record) => app(DriverAccountService::class)->deactivateAccount($record)),
        ];
    }

    /** @param  Driver  $record */
    protected function handleRecordUpdate(Model $record, array $data): Model
    {
        // Re-activating a driver counts against the licence again.
        if (($data['is_active'] ?? false) && ! $record->is_active) {
            DriverResource::guardLimits(fn () => app(DriverAccountService::class)->assertDriverLimit());
        }

        $record->update($data);

        return $record;
    }
}
