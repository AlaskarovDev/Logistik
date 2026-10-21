<?php

namespace App\Filament\App\Resources\Drivers\Pages;

use App\Filament\App\Resources\Drivers\DriverResource;
use App\Services\DriverAccountService;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Database\Eloquent\Model;

class CreateDriver extends CreateRecord
{
    protected static string $resource = DriverResource::class;

    protected function handleRecordCreation(array $data): Model
    {
        return DriverResource::guardLimits(fn () => app(DriverAccountService::class)->createWithAccount($data));
    }
}
