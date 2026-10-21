<?php

namespace App\Filament\App\Resources\Webhooks\Pages;

use App\Filament\App\Resources\Webhooks\WebhookEndpointResource;
use Filament\Resources\Pages\CreateRecord;

class CreateWebhookEndpoint extends CreateRecord
{
    protected static string $resource = WebhookEndpointResource::class;
}
