<?php

namespace App\Filament\App\Resources\MessagingChannels\Pages;

use App\Filament\App\Resources\MessagingChannels\MessagingChannelResource;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;

class ListMessagingChannels extends ListRecords
{
    protected static string $resource = MessagingChannelResource::class;

    protected function getHeaderActions(): array
    {
        return [CreateAction::make()];
    }
}
