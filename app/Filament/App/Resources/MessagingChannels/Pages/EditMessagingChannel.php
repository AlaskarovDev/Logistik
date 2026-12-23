<?php

namespace App\Filament\App\Resources\MessagingChannels\Pages;

use App\Filament\App\Resources\MessagingChannels\MessagingChannelResource;
use Filament\Resources\Pages\EditRecord;

class EditMessagingChannel extends EditRecord
{
    protected static string $resource = MessagingChannelResource::class;

    protected function mutateFormDataBeforeFill(array $data): array
    {
        $data['settings'] = $this->record->settings ?? [];
        unset($data['settings']['secret']); // never sent back to the browser

        return $data;
    }

    protected function mutateFormDataBeforeSave(array $data): array
    {
        return MessagingChannelResource::mergeSettings($data, $this->record);
    }
}
