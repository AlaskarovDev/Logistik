<?php

namespace App\Http\Controllers\Mobile;

use App\Http\Controllers\Controller;
use Filament\Auth\MultiFactor\App\AppAuthentication;
use App\Models\Driver;
use App\Models\MobileDevice;
use App\Models\User;
use App\Support\Modules;
use App\Support\Tenancy\CurrentTenant;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

/**
 * Mobile login. One Sanctum token per (user, device); logging in again on
 * the same device replaces the previous token.
 */
class AuthController extends Controller
{
    public function login(Request $request, CurrentTenant $current): JsonResponse
    {
        $data = $request->validate([
            'email' => ['required', 'email'],
            'password' => ['required', 'string'],
            'device_id' => ['required', 'string', 'max:120'],
            'device_name' => ['nullable', 'string', 'max:120'],
            'platform' => ['nullable', 'in:android,ios'],
            'app_version' => ['nullable', 'string', 'max:30'],
            'push_token' => ['nullable', 'string', 'max:255'],
            'otp' => ['nullable', 'string', 'max:30'],
        ]);

        $user = User::query()->where('email', $data['email'])->first();
        // Same work for unknown e-mails, so response time does not reveal accounts.
        static $dummyHash = null;
        $dummyHash ??= Hash::make(Str::random(32));
        $valid = Hash::check($data['password'], $user?->password ?? $dummyHash);
        if ($user === null || ! $valid) {
            activity('auth')->tap(fn ($a) => $a->tenant_id = $user?->tenant_id)
                ->withProperties(['email' => $data['email'], 'channel' => 'mobile'])->event('login_failed')->log('login_failed');

            return $this->error(422, 'invalid_credentials', __('E-poçt və ya şifrə yanlışdır.'));
        }

        $tenant = $user->tenant;
        if (! $user->is_active || $tenant === null || ! $tenant->hasModule(Modules::MOBILE)) {
            return $this->error(403, 'account_disabled', __('Hesab və ya mobil modul aktiv deyil.'));
        }

        $current->set($tenant);
        if (! Gate::forUser($user)->any(['mobile_driver.use', 'mobile_warehouse.use'])) {
            return $this->error(403, 'forbidden', __('Mobil tətbiqdən istifadə icazəniz yoxdur.'));
        }

        // Two-factor: same rules as the web panel.
        if (filled($user->getAppAuthenticationSecret())) {
            if (blank($data['otp'] ?? null)) {
                return $this->error(422, 'otp_required', __('İki faktorlu təsdiq kodunu daxil edin.'));
            }
            $mfa = AppAuthentication::make();
            $valid = $mfa->verifyCode($data['otp'], $user->getAppAuthenticationSecret(), true)
                || (filled($user->getAppAuthenticationRecoveryCodes()) && $mfa->verifyRecoveryCode($data['otp'], $user));
            if (! $valid) {
                activity('auth')->causedBy($user)->tap(fn ($a) => $a->tenant_id = $user->tenant_id)
                    ->withProperties(['channel' => 'mobile'])->event('login_failed')->log('otp_failed');

                return $this->error(422, 'invalid_otp', __('Təsdiq kodu yanlışdır.'));
            }
        } elseif ($tenant->setting('security.require_mfa')) {
            return $this->error(403, 'mfa_setup_required', __('Əvvəlcə veb paneldə iki faktorlu girişi aktivləşdirin.'));
        }

        $device = MobileDevice::query()->firstOrNew(['user_id' => $user->id, 'device_id' => $data['device_id']]);
        if ($device->is_blocked) {
            return $this->error(403, 'device_blocked', __('Bu cihaz bloklanıb.'));
        }
        $device->fill([
            'device_name' => $data['device_name'] ?? null,
            'platform' => $data['platform'] ?? null,
            'app_version' => $data['app_version'] ?? null,
            'push_token' => $data['push_token'] ?? $device->push_token,
            'last_seen_at' => now(),
            'last_ip' => $request->ip(),
        ])->save();

        $user->tokens()->where('name', $data['device_id'])->delete();
        $token = $user->createToken($data['device_id'], ['mobile'], now()->addDays(30));

        $user->forceFill(['last_login_at' => now(), 'last_login_ip' => $request->ip()])->saveQuietly();
        activity('auth')->causedBy($user)->tap(fn ($a) => $a->tenant_id = $user->tenant_id)
            ->withProperties(['channel' => 'mobile', 'device' => $data['device_name'] ?? $data['device_id']])->event('login')->log('login');

        return response()->json(['token' => $token->plainTextToken, 'expires_at' => $token->accessToken->expires_at?->toIso8601String()] + $this->profile($user));
    }

    public function me(Request $request): JsonResponse
    {
        return response()->json($this->profile($request->user()));
    }

    public function logout(Request $request): JsonResponse
    {
        $request->user()->currentAccessToken()?->delete();

        return response()->json(['ok' => true]);
    }

    private function profile(User $user): array
    {
        $tenant = $user->tenant;
        $driver = Driver::query()->where('user_id', $user->id)->first();
        $gate = Gate::forUser($user);

        return [
            'user' => ['id' => $user->id, 'name' => $user->name, 'email' => $user->email, 'locale' => $user->locale ?: $tenant->locale],
            'tenant' => ['name' => $tenant->name, 'currency' => $tenant->currency, 'timezone' => $tenant->timezone],
            'apps' => [
                'driver' => $gate->allows('mobile_driver.use') && $driver !== null,
                'warehouse' => $gate->allows('mobile_warehouse.use'),
            ],
            'driver' => $driver ? [
                'id' => $driver->id,
                'code' => $driver->code,
                'name' => $driver->name,
                'can_collect_cash' => $driver->can_collect_cash,
                'enforce_sequence' => $driver->enforce_sequence,
                'allow_remote_delivery' => $driver->allow_remote_delivery,
            ] : null,
            'config' => [
                'gps_interval_s' => (int) $tenant->setting('mobile.gps_interval_s', 30),
                'geofence_m' => (int) $tenant->setting('delivery.geofence_m', 300),
                'geofence_enforced' => (bool) $tenant->setting('delivery.geofence_enforced', true),
                'require_signature' => (bool) $tenant->setting('delivery.require_signature', false),
                'require_photo' => (bool) $tenant->setting('delivery.require_photo', false),
            ],
        ];
    }

    private function error(int $status, string $code, string $message): JsonResponse
    {
        return response()->json(['error' => ['code' => $code, 'message' => $message]], $status);
    }
}
