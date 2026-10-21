<?php

namespace App\Filament\App\Resources\Imports\Pages;

use App\Filament\App\Resources\Imports\ImportJobResource;
use App\Jobs\ProcessImport;
use App\Models\ImportJob;
use App\Support\Tenancy\CurrentTenant;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Database\Eloquent\Model;

class CreateImportJob extends CreateRecord
{
    protected static string $resource = ImportJobResource::class;

    protected function handleRecordCreation(array $data): Model
    {
        abort_unless(array_key_exists($data['type'], ImportJobResource::allowedTypes()), 403);

        $job = ImportJob::query()->create([
            'type' => $data['type'],
            'file_path' => $data['file_path'],
            'original_name' => $data['original_name'] ?? basename($data['file_path']),
            'dry_run' => (bool) ($data['dry_run'] ?? false),
            'user_id' => auth()->id(),
        ]);

        ProcessImport::dispatch($job->id, app(CurrentTenant::class)->id());

        return $job;
    }

    protected function getCreatedNotification(): ?Notification
    {
        return Notification::make()->success()->title(__('Fayl növbəyə əlavə edildi'))
            ->body(__('Nəticə hazır olanda bildiriş alacaqsınız.'));
    }

    protected function getRedirectUrl(): string
    {
        return ImportJobResource::getUrl('index');
    }
}
