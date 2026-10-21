<?php

namespace App\Filament\App\Resources\ApiClients\Pages;

use App\Filament\App\Resources\ApiClients\ApiClientResource;
use App\Models\ApiClient;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Database\Eloquent\Model;

class CreateApiClient extends CreateRecord
{
    protected static string $resource = ApiClientResource::class;

    protected function handleRecordCreation(array $data): Model
    {
        $client = new ApiClient($data);
        $client->created_by = auth()->id();
        $key = $client->issueKey();
        $client->save();

        ApiClientResource::showKeyOnce($key);

        return $client;
    }

    protected function getCreatedNotification(): ?\Filament\Notifications\Notification
    {
        return null; // the key notification replaces it
    }

    protected function getRedirectUrl(): string
    {
        return ApiClientResource::getUrl('index');
    }
}
