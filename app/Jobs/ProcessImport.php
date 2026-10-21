<?php

namespace App\Jobs;

use App\Models\ImportJob;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Import\ImportService;
use App\Support\Tenancy\CurrentTenant;
use Filament\Notifications\Notification;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Storage;

class ProcessImport implements ShouldQueue
{
    use Queueable;

    public int $timeout = 1800;

    public int $tries = 1;

    public function __construct(public int $importJobId, public int $tenantId)
    {
    }

    public function handle(CurrentTenant $current, ImportService $service): void
    {
        $tenant = Tenant::findOrFail($this->tenantId);

        $current->runAs($tenant, function () use ($service) {
            $job = ImportJob::query()->findOrFail($this->importJobId);
            $user = $job->user_id ? User::find($job->user_id) : null;
            if ($user) {
                Auth::setUser($user); // order events record who imported
            }

            try {
                $service->run($job, Storage::disk('local')->path($job->file_path));
            } finally {
                Storage::disk('local')->delete($job->file_path);
                Auth::forgetGuards(); // never leak this user into the next job of the worker
            }

            if ($user) {
                $job->refresh();
                Notification::make()
                    ->title(__('İdxal tamamlandı: :name', ['name' => $job->original_name]))
                    ->body(__('Yeni: :c, yenilənən: :u, xəta: :f', ['c' => $job->created_count, 'u' => $job->updated_count, 'f' => $job->failed_count]))
                    ->{$job->failed_count || $job->status === 'failed' ? 'warning' : 'success'}()
                    ->sendToDatabase($user);
            }
        });
    }
}
