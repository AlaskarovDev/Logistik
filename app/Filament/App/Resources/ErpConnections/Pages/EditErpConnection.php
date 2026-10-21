<?php

namespace App\Filament\App\Resources\ErpConnections\Pages;

use App\Filament\App\Resources\ErpConnections\ErpConnectionResource;
use Filament\Resources\Pages\EditRecord;

class EditErpConnection extends EditRecord
{
    protected static string $resource = ErpConnectionResource::class;

    protected function mutateFormDataBeforeFill(array $data): array
    {
        $settings = $this->record->settings ?? [];
        unset($settings['password']); // never sent back to the browser
        if (isset($settings['mapping'])) {
            $settings['mapping_json'] = json_encode($settings['mapping'], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE);
        }
        $data['settings'] = $settings;

        return $data;
    }

    protected function mutateFormDataBeforeSave(array $data): array
    {
        return ErpConnectionResource::mergeSettings($data, $this->record);
    }
}
