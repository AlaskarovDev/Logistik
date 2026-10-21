<?php

namespace App\Filament\App\Resources\Webhooks\Pages;

use App\Filament\App\Resources\Webhooks\WebhookEndpointResource;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;

class ListWebhookEndpoints extends ListRecords
{
    protected static string $resource = WebhookEndpointResource::class;

    protected function getHeaderActions(): array
    {
        return [CreateAction::make()];
    }
}
