<?php

namespace App\Http\Middleware;

use App\Models\Driver;
use App\Models\MobileDevice;
use App\Support\Modules;
use App\Support\Tenancy\CurrentTenant;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Symfony\Component\HttpFoundation\Response;

/**
 * Guards the mobile API (after auth:sanctum): the token must be a mobile
 * token, the device not blocked, the tenant licensed for the mobile module
 * and, for driver routes ("mobile.client:driver"), the user linked to an
 * active driver record.
 */
class EnsureMobileClient
{
    public function __construct(private CurrentTenant $current)
    {
    }

    public function handle(Request $request, Closure $next, ?string $role = null): Response
    {
        $user = $request->user();
        $token = $user?->currentAccessToken();

        if ($token === null || ! $token->can('mobile')) {
            return $this->deny(401, 'unauthenticated', __('Mobil token tələb olunur.'));
        }

        $tenant = $user->tenant;
        if (! $user->is_active || $tenant === null || ! $tenant->hasModule(Modules::MOBILE)) {
            $token->delete();

            return $this->deny(403, 'account_disabled', __('Hesab və ya mobil modul aktiv deyil.'));
        }
        $this->current->set($tenant);

        $device = MobileDevice::query()->where('user_id', $user->id)->where('device_id', $token->name)->first();
        if ($device?->is_blocked) {
            $token->delete();

            return $this->deny(403, 'device_blocked', __('Bu cihaz bloklanıb.'));
        }
        if ($device && ($device->last_seen_at === null || $device->last_seen_at->lt(now()->subMinutes(2)))) {
            $device->forceFill(['last_seen_at' => now(), 'last_ip' => $request->ip()])->saveQuietly();
        }

        if ($role === 'driver') {
            if (! Gate::allows('mobile_driver.use')) {
                return $this->deny(403, 'forbidden', __('Sürücü tətbiqi üçün icazəniz yoxdur.'));
            }
            $driver = Driver::query()->where('user_id', $user->id)->where('is_active', true)->first();
            if ($driver === null) {
                return $this->deny(403, 'no_driver_profile', __('Hesabınız sürücü profilinə bağlı deyil.'));
            }
            $request->attributes->set('driver', $driver);
        }

        if ($role === 'warehouse' && ! Gate::allows('mobile_warehouse.use')) {
            return $this->deny(403, 'forbidden', __('Anbar tətbiqi üçün icazəniz yoxdur.'));
        }

        app()->setLocale($user->locale ?: $tenant->locale ?: config('app.locale'));

        return $next($request);
    }

    private function deny(int $status, string $code, string $message): Response
    {
        return response()->json(['error' => ['code' => $code, 'message' => $message]], $status);
    }
}
