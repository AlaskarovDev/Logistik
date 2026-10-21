<?php

namespace App\Filament\App\Resources\ErpConnections\Pages;

use App\Filament\App\Resources\ErpConnections\ErpConnectionResource;
use Filament\Resources\Pages\CreateRecord;

class CreateErpConnection extends CreateRecord
{
    protected static string $resource = ErpConnectionResource::class;

    protected function mutateFormDataBeforeCreate(array $data): array
    {
        return ErpConnectionResource::mergeSettings($data);
    }
}
