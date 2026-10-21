<?php

namespace App\Filament\App\Resources\ApiClients\Pages;

use App\Filament\App\Resources\ApiClients\ApiClientResource;
use Filament\Resources\Pages\EditRecord;

class EditApiClient extends EditRecord
{
    protected static string $resource = ApiClientResource::class;
}
