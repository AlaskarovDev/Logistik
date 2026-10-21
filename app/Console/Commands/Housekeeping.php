<?php

namespace App\Console\Commands;

use App\Jobs\DeliverWebhook;
use App\Models\GpsPing;
use App\Models\IdempotencyKey;
use App\Models\IntegrationLog;
use App\Models\Tenant;
use App\Models\WebhookDelivery;
use App\Services\Wms\ReplenishmentService;
use App\Support\Modules;
use App\Support\Tenancy\CurrentTenant;
use App\Support\Tenancy\TenantScope;
use Illuminate\Console\Command;

class Housekeeping extends Command
{
    protected $signature = 'qsl:housekeeping {task : replenish|webhooks|prune}';

    protected $description = 'Periodic maintenance: WMS replenishment, stuck webhook recovery, data retention';

    public function handle(CurrentTenant $current): int
    {
        return match ($this->argument('task')) {
            'replenish' => $this->replenish($current),
            'webhooks' => $this->webhooks(),
            'prune' => $this->prune(),
            default => self::INVALID,
        };
    }

    private function replenish(CurrentTenant $current): int
    {
        $total = 0;
        Tenant::query()->where('is_active', true)->each(function (Tenant $tenant) use ($current, &$total) {
            if ($tenant->hasModule(Modules::WMS)) {
                $total += $current->runAs($tenant, fn () => app(ReplenishmentService::class)->run());
            }
        });
        $this->info("{$total} replenishment task(s) created.");

        return self::SUCCESS;
    }

    /** Re-queue pending deliveries whose retry is overdue (e.g. queue restarted). */
    private function webhooks(): int
    {
        $count = 0;
        WebhookDelivery::query()->withoutGlobalScope(TenantScope::class)
            ->where('status', WebhookDelivery::STATUS_PENDING)
            ->where('next_attempt_at', '<', now()->subMinutes(10))
            ->orderBy('id')->limit(1000)->get(['id', 'tenant_id'])
            ->each(function ($delivery) use (&$count) {
                DeliverWebhook::dispatch($delivery->id, $delivery->tenant_id);
                $count++;
            });
        $this->info("{$count} webhook delivery(ies) re-queued.");

        return self::SUCCESS;
    }

    private function prune(): int
    {
        $keys = IdempotencyKey::query()->withoutGlobalScope(TenantScope::class)
            ->where('created_at', '<', now()->subHours(config('integrations.idempotency_ttl_hours')))->delete();
        $pings = GpsPing::query()->withoutGlobalScope(TenantScope::class)->where('recorded_at', '<', now()->subDays(180))->delete();
        $logs = IntegrationLog::query()->withoutGlobalScope(TenantScope::class)->where('created_at', '<', now()->subDays(90))->delete();
        $deliveries = WebhookDelivery::query()->withoutGlobalScope(TenantScope::class)
            ->where('status', WebhookDelivery::STATUS_SUCCESS)->where('created_at', '<', now()->subDays(30))->delete();

        $this->info("pruned: idempotency={$keys} gps={$pings} integration_logs={$logs} webhook_deliveries={$deliveries}");

        return self::SUCCESS;
    }
}
