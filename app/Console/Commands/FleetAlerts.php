<?php

namespace App\Console\Commands;

use App\Models\Tenant;
use App\Models\User;
use App\Services\Fleet\FleetService;
use App\Support\Modules;
use App\Support\Tenancy\CurrentTenant;
use Filament\Notifications\Notification;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Gate;

class FleetAlerts extends Command
{
    protected $signature = 'fleet:alerts {--days=30}';

    protected $description = 'Notify fleet managers about expiring documents and due maintenance';

    public function handle(CurrentTenant $current, FleetService $fleet): int
    {
        $days = (int) $this->option('days');
        $sent = 0;

        Tenant::query()->orderBy('id')->each(function (Tenant $tenant) use ($current, $fleet, $days, &$sent) {
            if (! $tenant->hasModule(Modules::FLEET)) {
                return;
            }

            $current->runAs($tenant, function () use ($tenant, $fleet, $days, &$sent) {
                $docs = $fleet->expiringDocuments($days);
                $due = $fleet->dueMaintenance();
                if ($docs->isEmpty() && $due->isEmpty()) {
                    return;
                }

                $users = User::query()->ofTenant($tenant->id)->where('is_active', true)->orderBy('id')->get()
                    ->filter(fn (User $u) => Gate::forUser($u)->allows('fleet.view'));
                if ($users->isEmpty()) {
                    return;
                }

                $lines = $docs->take(10)->map(fn ($d) => "• {$d['subject']} — {$d['type']}: ".$d['expires_at']->format('d.m.Y')
                    .($d['days_left'] < 0 ? ' ('.__('vaxtı keçib').')' : ' ('.__(':n gün', ['n' => $d['days_left']]).')'))
                    ->merge($due->take(10)->map(fn ($s) => '• '.($s->vehicle?->plate ?? '—').' — '.$s->name))
                    ->implode("\n");

                Notification::make()
                    ->title(__('Avtopark: :d sənəd, :m servis diqqət tələb edir', ['d' => $docs->count(), 'm' => $due->count()]))
                    ->body($lines)
                    ->warning()
                    ->sendToDatabase($users);

                $sent += $users->count();
            });
        });

        $this->info("Notifications sent: {$sent}");

        return self::SUCCESS;
    }
}
