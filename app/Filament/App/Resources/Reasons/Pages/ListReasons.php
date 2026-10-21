<?php

namespace App\Filament\App\Resources\Reasons\Pages;

use App\Filament\App\Resources\Reasons\ReasonResource;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;

class ListReasons extends ListRecords
{
    protected static string $resource = ReasonResource::class;

    protected function getHeaderActions(): array
    {
        return [CreateAction::make()];
    }
}
