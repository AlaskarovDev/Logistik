<?php

namespace App\Filament\App\Resources\Orders\Pages;

use App\Filament\App\Resources\Orders\OrderResource;
use App\Models\Order;
use App\Services\Orders\OrderLockedException;
use App\Services\Orders\OrderService;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\EditRecord;
use Filament\Support\Exceptions\Halt;
use Illuminate\Database\Eloquent\Model;

class EditOrder extends EditRecord
{
    protected static string $resource = OrderResource::class;

    protected function mutateFormDataBeforeFill(array $data): array
    {
        $data['lines'] = $this->record->lines->map(fn ($line) => [
            'item_id' => $line->item_id,
            'unit' => $line->unit,
            'quantity' => $line->quantity,
            'unit_price' => $line->unit_price,
        ])->all();

        if (! $this->record->delivery_fee_manual) {
            $data['delivery_fee'] = null; // shown as "by tariff"
        }

        return $data;
    }

    /** @param  Order  $record */
    protected function handleRecordUpdate(Model $record, array $data): Model
    {
        $payload = OrderResource::toPayload($data) + ['number' => $record->number];
        if ($record->external_id !== null) {
            $payload['external_id'] = $record->external_id;
        }

        try {
            return app(OrderService::class)->upsert($payload, $record->source, 'web', auth()->id())[0];
        } catch (OrderLockedException $e) {
            Notification::make()->danger()->title($e->getMessage())->send();

            throw new Halt;
        }
    }

    protected function getRedirectUrl(): string
    {
        return OrderResource::getUrl('view', ['record' => $this->record]);
    }
}
