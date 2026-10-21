<?php

namespace App\Console\Commands;

use App\Models\Tenant;
use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/**
 * One-time: give the bootstrap accounts (platform admin, demo company users)
 * the passwords configured in .env. Runs only once per install (marker file),
 * so passwords changed later by the users are never overwritten.
 */
class SyncSeedCredentials extends Command
{
    protected $signature = 'qsl:sync-seed-credentials {--force : run again even if already done}';

    protected $description = 'Set bootstrap account passwords from SEED_* settings (once)';

    private const MARKER = '.seed-credentials-synced';

    public function handle(): int
    {
        if (Storage::disk('local')->exists(self::MARKER) && ! $this->option('force')) {
            return self::SUCCESS;
        }

        $platformPassword = (string) config('qsl.seed.platform_password');
        $demoPassword = (string) config('qsl.seed.demo_password');
        if (strlen($platformPassword) < 12 || strlen($demoPassword) < 12) {
            $this->warn('SEED_PLATFORM_PASSWORD / SEED_DEMO_PASSWORD must be set (12+ chars); nothing changed.');

            return self::SUCCESS;
        }

        $updated = 0;
        $platform = User::query()->where('email', config('qsl.seed.platform_email'))->where('is_platform_admin', true)->first();
        if ($platform) {
            $updated += $this->reset($platform, $platformPassword);
        }

        $demo = Tenant::query()->where('slug', 'demo')->first();
        if ($demo) {
            User::query()->where('tenant_id', $demo->id)
                ->where(fn ($q) => $q->where('email', config('qsl.seed.demo_email'))->orWhere('email', 'like', '%@demo.qsl.local'))
                ->each(function (User $user) use ($demoPassword, &$updated) {
                    $updated += $this->reset($user, $demoPassword);
                });
        }

        Storage::disk('local')->put(self::MARKER, now()->toIso8601String());
        $this->info("{$updated} bootstrap account password(s) set.");

        return self::SUCCESS;
    }

    private function reset(User $user, string $password): int
    {
        $user->forceFill(['password' => $password, 'password_changed_at' => now(), 'remember_token' => null])->save();
        DB::table('sessions')->where('user_id', $user->id)->delete();
        $user->tokens()->delete();

        return 1;
    }
}
