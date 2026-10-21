<?php

namespace App\Filament\App\Resources\Wms\Counts\Pages;

use App\Filament\App\Resources\Wms\Counts\CountSessionResource;
use App\Services\Wms\CountService;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Database\Eloquent\Model;

class CreateCountSession extends CreateRecord
{
    protected static string $resource = CountSessionResource::class;

    protected function handleRecordCreation(array $data): Model
    {
        $locations = array_values(array_map('intval', $data['location_ids'] ?? []));

        return app(CountService::class)->open(
            (int) $data['warehouse_id'],
            $locations === [] ? null : $locations,
            (bool) ($data['blind'] ?? true),
            auth()->id(),
            $data['notes'] ?? null,
        );
    }

    protected function getRedirectUrl(): string
    {
        return CountSessionResource::getUrl('view', ['record' => $this->record]);
    }
}
