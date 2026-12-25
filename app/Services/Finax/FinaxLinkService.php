<?php

namespace App\Services\Finax;

use App\Filament\App\Resources\Users\UserResource;
use App\Models\ApiClient;
use App\Models\FinaxConnection;
use App\Models\Tenant;
use App\Models\User;
use App\Models\WebhookEndpoint;
use App\Support\Http\OutboundUrlGuard;
use App\Support\Modules;
use App\Support\Tenancy\CurrentTenant;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;

/** Pairing with Finax: one-time code, keys, webhook endpoint, unlinking. */
class FinaxLinkService
{
    public const CODE_MINUTES = 15;

    /** No 0/O, 1/I/L: the code is read from one screen and typed into another. */
    private const CODE_ALPHABET = 'ABCDEFGHJKMNPQRSTUVWXYZ23456789';

    private const SCOPES = [
        'master:read', 'master:write', 'orders:read', 'orders:write', 'trips:read',
        'stock:read', 'stock:write', 'drivers:write', 'users:sync',
    ];

    private const EVENTS = [
        'order.created', 'order.updated', 'order.status_changed', 'order.delivered', 'order.failed', 'order.cancelled',
        'trip.dispatched', 'trip.completed', 'trip.expense', 'payment.collected', 'receipt.completed',
    ];

    public function __construct(private CurrentTenant $current)
    {
    }

    /** Creates a code for the current tenant and returns it once; an existing link keeps working until the code is used. */
    public function issueCode(): string
    {
        $code = '';
        for ($i = 0; $i < 12; $i++) {
            $code .= self::CODE_ALPHABET[random_int(0, strlen(self::CODE_ALPHABET) - 1)];
        }

        $connection = FinaxConnection::query()->first() ?? new FinaxConnection;
        $connection->fill(['code_hash' => self::hashCode($code), 'code_expires_at' => now()->addMinutes(self::CODE_MINUTES)])->save();
        activity('security')->event('finax_code_created')->log('finax_code_created');

        return implode('-', str_split($code, 4));
    }

    /**
     * @param  array{code: string, finax_url: string, hook_url: string, firm: string, voen?: string|null}  $data
     * @return array<string, mixed> the pairing response, the only time the secrets are shown
     */
    public function pair(#[\SensitiveParameter] array $data): array
    {
        $hash = self::hashCode($data['code']);
        $valid = fn () => FinaxConnection::query()->withoutGlobalScopes()->where('code_hash', $hash)->where('code_expires_at', '>', now());

        $found = $valid()->first();
        if ($found === null) {
            throw new FinaxDenied('invalid_code', __('Kod yanlışdır və ya vaxtı bitib. Yeni kod yaradın.'), 422);
        }
        $tenant = Tenant::query()->findOrFail($found->tenant_id);
        if (! $tenant->hasModule(Modules::INTEGRATIONS)) {
            throw new FinaxDenied('not_licensed', __('Şirkətin lisenziyası aktiv deyil və ya inteqrasiya modulu yoxdur.'));
        }

        // Checked only for a valid code, so strangers cannot make this server look up hosts.
        $finaxUrl = self::checkedUrl($data['finax_url'], $data['hook_url']);

        return $this->current->runAs($tenant, fn () => DB::transaction(function () use ($data, $hash, $valid, $found, $tenant, $finaxUrl) {
            // The conditional update is what makes the code one-time: of two simultaneous requests only one changes the row.
            if ($valid()->toBase()->update(['code_hash' => null, 'code_expires_at' => null]) !== 1) {
                throw new FinaxDenied('invalid_code', __('Kod yanlışdır və ya vaxtı bitib. Yeni kod yaradın.'), 422);
            }
            $connection = $found->refresh();
            $this->disableKeys($connection);

            // User ids of another firm mean other people.
            if ($connection->finax_url !== null && $connection->finax_url !== $finaxUrl) {
                User::query()->withTrashed()->ofTenant($tenant->id)->toBase()->update(['finax_user_id' => null]);
            }

            $client = new ApiClient(['name' => 'Finax', 'default_source' => 'finax', 'scopes' => self::SCOPES]);
            $key = $client->issueKey();
            $client->save();

            $ssoSecret = Str::random(64);
            $hookSecret = Str::random(64);
            $endpoint = WebhookEndpoint::query()->create([
                'name' => 'Finax', 'url' => $data['hook_url'], 'secret' => $hookSecret, 'events' => self::EVENTS,
            ]);

            $connection->update([
                'cid' => 'fx_'.Str::lower(Str::random(24)),
                'sso_secret' => $ssoSecret,
                'hook_secret' => $hookSecret,
                'finax_url' => $finaxUrl,
                'firm' => $data['firm'],
                'voen' => $data['voen'] ?? null,
                'api_client_id' => $client->id,
                'webhook_endpoint_id' => $endpoint->id,
                'linked_at' => now(),
                'is_active' => true,
            ]);
            activity('security')->event('finax_linked')->withProperties(['firm' => $data['firm'], 'finax_url' => $finaxUrl])->log('finax_linked');

            return [
                'cid' => $connection->cid,
                'app_url' => self::appUrl(),
                'api_key' => $key,
                'sso_secret' => $ssoSecret,
                'hook_secret' => $hookSecret,
                'tenant' => ['name' => $tenant->name],
                'modules' => array_values($tenant->modules ?? []),
                'roles' => UserResource::roleOptions(),
            ];
        }));
    }

    /** Ends the link of the current tenant: keys and secrets stop working and Finax-made accounts are signed out. */
    public function unlink(FinaxConnection $connection): void
    {
        DB::transaction(function () use ($connection) {
            $this->disableKeys($connection);
            $connection->update([
                'cid' => null, 'sso_secret' => null, 'hook_secret' => null,
                'code_hash' => null, 'code_expires_at' => null, 'is_active' => false,
            ]);
            User::query()->ofTenant($connection->tenant_id)->where('finax_managed', true)->get()
                ->each(fn (User $user) => UserResource::revokeAccess($user));
            activity('security')->event('finax_unlinked')->withProperties(['firm' => $connection->firm])->log('finax_unlinked');
        });
    }

    public static function appUrl(): string
    {
        return rtrim((string) config('app.url'), '/');
    }

    private function disableKeys(FinaxConnection $connection): void
    {
        ApiClient::query()->find($connection->api_client_id)?->update(['is_active' => false]);
        WebhookEndpoint::query()->find($connection->webhook_endpoint_id)?->update(['is_active' => false, 'disabled_at' => now()]);
    }

    private static function hashCode(#[\SensitiveParameter] string $code): string
    {
        return hash('sha256', preg_replace('/[^A-Z0-9]/', '', strtoupper($code)));
    }

    /** Both addresses must be plain http(s) on one origin and public. Returns the Finax address without a trailing slash. */
    private static function checkedUrl(string $finaxUrl, string $hookUrl): string
    {
        $origin = function (string $url): ?string {
            $parts = parse_url($url);
            if (! is_array($parts) || preg_match('/[\s\\\\]/', $url) || isset($parts['user']) || isset($parts['pass']) || ! isset($parts['host'], $parts['scheme'])) {
                return null;
            }
            $scheme = strtolower($parts['scheme']);

            return $scheme.'://'.strtolower($parts['host']).':'.($parts['port'] ?? ($scheme === 'https' ? 443 : 80));
        };

        $finaxOrigin = $origin($finaxUrl);
        if ($finaxOrigin === null || $finaxOrigin !== $origin($hookUrl) || strpbrk($finaxUrl, '?#') !== false) {
            throw new FinaxDenied('invalid_url', __('Finax ünvanı yanlışdır: finax_url və hook_url eyni saytda olmalıdır.'), 422);
        }
        try {
            OutboundUrlGuard::assertAllowed($hookUrl);
        } catch (InvalidArgumentException $e) {
            throw new FinaxDenied('invalid_url', $e->getMessage(), 422);
        }

        return rtrim($finaxUrl, '/');
    }
}
