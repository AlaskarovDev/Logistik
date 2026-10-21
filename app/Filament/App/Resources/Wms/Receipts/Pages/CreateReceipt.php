<?php

namespace App\Filament\App\Resources\Wms\Receipts\Pages;

use App\Filament\App\Resources\Wms\Receipts\ReceiptResource;
use App\Services\Wms\ReceivingService;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Database\Eloquent\Model;

class CreateReceipt extends CreateRecord
{
    protected static string $resource = ReceiptResource::class;

    protected function handleRecordCreation(array $data): Model
    {
        $data['lines'] = array_values($data['lines'] ?? []);

        return app(ReceivingService::class)->create($data, auth()->id());
    }

    protected function getRedirectUrl(): string
    {
        return ReceiptResource::getUrl('view', ['record' => $this->record]);
    }
}
