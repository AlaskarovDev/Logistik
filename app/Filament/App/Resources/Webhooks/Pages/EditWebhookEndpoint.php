<?php

namespace App\Filament\App\Resources\Webhooks\Pages;

use App\Filament\App\Resources\Webhooks\WebhookEndpointResource;
use Filament\Resources\Pages\EditRecord;

class EditWebhookEndpoint extends EditRecord
{
    protected static string $resource = WebhookEndpointResource::class;

    protected function mutateFormDataBeforeSave(array $data): array
    {
        // Re-enabling an endpoint resets its failure counter.
        if (($data['is_active'] ?? false) && ! $this->record->is_active) {
            $data['consecutive_failures'] = 0;
            $data['disabled_at'] = null;
        }

        return $data;
    }
}
