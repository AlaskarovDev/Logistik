<?php

namespace App\Providers;

use App\Models\User;
use App\Services\Routing\OsrmClient;
use Dedoc\Scramble\Scramble;
use Dedoc\Scramble\Support\Generator\OpenApi;
use Dedoc\Scramble\Support\Generator\SecurityScheme;
use App\Support\Permissions;
use App\Support\Tenancy\CurrentTenant;
use Illuminate\Auth\Events\Failed;
use Illuminate\Auth\Events\Login;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\ServiceProvider;
use Illuminate\Validation\Rules\Password;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->scoped(CurrentTenant::class);
        $this->app->bind(OsrmClient::class, fn () => new OsrmClient(config('integrations.routing.osrm_url')));
    }

    public function boot(): void
    {
        Model::preventLazyLoading(! $this->app->isProduction());
        Model::preventSilentlyDiscardingAttributes(! $this->app->isProduction());

        if ($this->app->isProduction()) {
            // Links in e-mails (password reset) must never use a client-supplied Host.
            URL::forceRootUrl(config('app.url'));
            URL::forceScheme('https');
        }

        Password::defaults(fn () => Password::min(10)->letters()->mixedCase()->numbers()
            ->when($this->app->isProduction(), fn (Password $rule) => $rule->uncompromised()));

        Scramble::configure()->withDocumentTransformers(function (OpenApi $openApi): void {
            $openApi->secure(SecurityScheme::http('bearer', 'qsl_<prefix>_<secret>'));
        });

        // Queue workers are long-lived: start every job without a user or tenant.
        // (A "sync" job runs inside its caller and must leave the caller's context alone.)
        Queue::before(function (JobProcessing $event): void {
            if ($event->connectionName === 'sync') {
                return;
            }
            Auth::forgetGuards();
            app(CurrentTenant::class)->set(null);
        });

        $this->configureAuthorization();
        $this->configureRateLimits();
        $this->configureAuthEvents();
    }

    private function configureAuthorization(): void
    {
        Gate::before(function (User $user, string $ability) {
            $tenant = app(CurrentTenant::class)->get();

            // Platform admins act outside any tenant (platform panel).
            if ($tenant === null) {
                return $user->is_platform_admin ? true : null;
            }

            if ($user->tenant_id !== $tenant->id || ! $user->is_active) {
                return false;
            }

            // Catalog permissions are resolved here (spatie's own gate hook is
            // disabled) so that a module the tenant has not licensed is denied
            // even when a role grants it.
            $module = Permissions::moduleOf($ability);
            if ($module === null) {
                return null; // not a catalog permission: fall through to policies
            }

            return $tenant->hasModule($module) && $user->checkPermissionTo($ability, 'web');
        });
    }

    private function configureRateLimits(): void
    {
        RateLimiter::for('api', fn (Request $request) => Limit::perMinute(120)
            ->by($request->user()?->id ?: $request->attributes->get('api_client_id') ?: $request->ip()));

        RateLimiter::for('integration', fn (Request $request) => Limit::perMinute(600)
            ->by($request->attributes->get('api_client_id') ?: $request->ip()));

        RateLimiter::for('telemetry', fn (Request $request) => Limit::perMinute(3000)
            ->by(($request->header('X-Api-Key') ?: $request->bearerToken()) ? 'k:'.hash('sha256', (string) ($request->header('X-Api-Key') ?: $request->bearerToken())).'|'.$request->ip() : $request->ip()));

        RateLimiter::for('finax-pair', fn (Request $request) => Limit::perMinute(10)->by($request->ip()));

        // A whole office can share one address.
        RateLimiter::for('finax-sso', fn (Request $request) => Limit::perMinute(60)->by($request->ip()));

        RateLimiter::for('mobile-login', fn (Request $request) => [
            Limit::perMinute(10)->by($request->ip()),
            Limit::perMinute(5)->by(strtolower((string) $request->input('email')).'|'.$request->ip()),
        ]);
    }

    private function configureAuthEvents(): void
    {
        Event::listen(function (Login $event): void {
            if (! $event->user instanceof User) {
                return;
            }

            $event->user->forceFill([
                'last_login_at' => now(),
                'last_login_ip' => request()->ip(),
            ])->saveQuietly();

            activity('auth')
                ->tap(fn ($activity) => $activity->tenant_id = $event->user->tenant_id)
                ->causedBy($event->user)
                ->event('login')
                ->log('login');
        });

        Event::listen(function (Failed $event): void {
            activity('auth')
                ->tap(fn ($activity) => $activity->tenant_id = $event->user?->tenant_id)
                ->withProperties(['email' => $event->credentials['email'] ?? null])
                ->event('login_failed')
                ->log('login_failed');
        });
    }
}
