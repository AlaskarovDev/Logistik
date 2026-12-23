<?php

namespace App\Filament\App\Resources\MessagingChannels\Pages;

use App\Filament\App\Resources\MessagingChannels\MessagingChannelResource;
use Filament\Resources\Pages\CreateRecord;

class CreateMessagingChannel extends CreateRecord
{
    protected static string $resource = MessagingChannelResource::class;

    protected function mutateFormDataBeforeCreate(array $data): array
    {
        return MessagingChannelResource::mergeSettings($data);
    }
}
