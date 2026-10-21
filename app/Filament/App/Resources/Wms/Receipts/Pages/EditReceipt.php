<?php

namespace App\Filament\App\Resources\Wms\Receipts\Pages;

use App\Filament\App\Resources\Wms\Receipts\ReceiptResource;
use App\Models\Wms\Receipt;
use Filament\Resources\Pages\EditRecord;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;

class EditReceipt extends EditRecord
{
    protected static string $resource = ReceiptResource::class;

    protected function mutateFormDataBeforeFill(array $data): array
    {
        $data['lines'] = $this->record->lines->map(fn ($line) => [
            'item_id' => $line->item_id,
            'expected_qty' => $line->expected_qty,
            'lot_no' => $line->lot_no,
            'expiry_date' => $line->expiry_date?->toDateString(),
        ])->all();

        return $data;
    }

    /** @param  Receipt  $record */
    protected function handleRecordUpdate(Model $record, array $data): Model
    {
        // Only "expected" receipts are editable, so nothing has been booked yet.
        return DB::transaction(function () use ($record, $data) {
            $lines = array_values(Arr::pull($data, 'lines', []));
            $record->update(Arr::only($data, ['warehouse_id', 'supplier_name', 'supplier_document', 'expected_at', 'blind', 'notes']));
            $record->lines()->delete();
            foreach ($lines as $line) {
                $record->lines()->create(Arr::only($line, ['item_id', 'expected_qty', 'lot_no', 'expiry_date']));
            }

            return $record;
        });
    }

    protected function getRedirectUrl(): string
    {
        return ReceiptResource::getUrl('view', ['record' => $this->record]);
    }
}
