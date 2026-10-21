<?php

namespace App\Filament\App\Resources\Wms\Receipts\Pages;

use App\Filament\App\Resources\Wms\Receipts\ReceiptResource;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;

class ListReceipts extends ListRecords
{
    protected static string $resource = ReceiptResource::class;

    protected function getHeaderActions(): array
    {
        return [CreateAction::make()];
    }
}
