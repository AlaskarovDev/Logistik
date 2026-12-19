<?php

namespace App\Jobs;

use App\Models\MobileDevice;
use App\Models\Tenant;
use App\Services\Push\FcmClient;
use App\Services\Push\FcmException;
use App\Support\Tenancy\CurrentTenant;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

/** Fans a notification out to one job per device, so a retry never repeats a delivered one. */
class SendPush implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    /** @var list<int> */
    public array $backoff = [30, 120];

    /** @param  array<string, string>  $data */
    public function __construct(
        public int $tenantId,
        public int $userId,
        public string $title,
        public string $body,
        public array $data = [],
        public ?int $deviceId = null,
    ) {
    }

    public function handle(CurrentTenant $current, FcmClient $fcm): void
    {
        $tenant = Tenant::find($this->tenantId);
        if ($tenant === null || ! $fcm->isConfigured()) {
            return;
        }

        $current->runAs($tenant, function () use ($fcm) {
            $devices = MobileDevice::query()->where('user_id', $this->userId)
                ->where('is_blocked', false)->whereNotNull('push_token')->orderBy('id');

            if ($this->deviceId === null) {
                foreach ($devices->pluck('id') as $id) {
                    self::dispatch($this->tenantId, $this->userId, $this->title, $this->body, $this->data, $id);
                }

                return;
            }

            $device = $devices->whereKey($this->deviceId)->first();
            if ($device !== null && ! $fcm->send($device->push_token, $this->title, $this->body, $this->data)) {
                $device->forceFill(['push_token' => null])->save();
            }
        });
    }

    public function failed(?Throwable $e): void
    {
        report($e ?? new FcmException('Push was not delivered.'));
    }
}
