<?php

namespace App\Http\Controllers\Finax;

use App\Http\Controllers\Controller;
use App\Models\FinaxConnection;
use App\Models\User;
use App\Services\Finax\FinaxDenied;
use App\Services\Finax\FinaxToken;
use App\Services\Finax\FinaxUserService;
use App\Support\Finax;
use App\Support\Modules;
use App\Support\Tenancy\CurrentTenant;
use Filament\Notifications\Notification;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/** Sign-in from Finax with a signed one-time link. */
class SsoController extends Controller
{
    public function __invoke(Request $request, CurrentTenant $current, FinaxUserService $users): Response
    {
        $connection = null;
        try {
            [$connection, $data] = FinaxToken::open($request->query('token'));
            $response = $this->signIn($request, $current, $users, $connection, $data);
        } catch (FinaxDenied $e) {
            if ($connection !== null) { // only signed requests are logged, so strangers cannot fill the journal
                $this->audit($connection, 'sso_failed', ['reason' => $e->reason, 'finax_user_id' => $data['sub'] ?? null]);
            }
            $response = response()->view('public.finax-error', ['reason' => $e->getMessage(), 'finaxUrl' => $connection?->finax_url], $e->status);
        }

        $response->headers->set('Referrer-Policy', 'no-referrer');
        $response->headers->set('Cache-Control', 'no-store');

        return $response;
    }

    /** @param  array<string, mixed>  $data */
    private function signIn(Request $request, CurrentTenant $current, FinaxUserService $users, FinaxConnection $connection, array $data): Response
    {
        $claims = FinaxToken::claim($connection, $data);

        $tenant = $connection->tenant;
        if (! $tenant->hasModule(Modules::INTEGRATIONS)) {
            throw new FinaxDenied('not_licensed', __('Şirkətin Logistic lisenziyası aktiv deyil.'));
        }
        $current->set($tenant);

        $user = $users->find($claims);
        if ($user !== null && ! $user->is_active) {
            throw new FinaxDenied('inactive', __('Hesabınız aktiv deyil. Şirkətinizin administratoruna müraciət edin.'));
        }

        if (! $claims['mfa'] && ($tenant->setting('security.require_mfa') || filled($user?->getAppAuthenticationSecret()))) {
            $this->audit($connection, 'sso_mfa_required', ['finax_user_id' => $claims['sub']], $user);
            if (Auth::guard('web')->check() && ! Auth::guard('web')->user()->is($user)) {
                // Otherwise the login page would lead into the account of the previous person.
                Auth::guard('web')->logout();
                $request->session()->invalidate();
            }
            Notification::make()->warning()->persistent()
                ->title(__('İki faktorlu giriş lazımdır'))
                ->body(__('Finax-da iki faktorlu girişi aktivləşdirin və ya burada e-poçt və şifrə ilə daxil olun.'))
                ->send();

            return redirect('/app/login');
        }

        try {
            $user = $users->save($user, $claims);
        } catch (UniqueConstraintViolationException) {
            // The same person opened two links at once and the other request created the account.
            $user = $users->save($users->find($claims), $claims);
        }

        // Start clean: nothing of a previous user of this browser may stay in the session.
        $request->session()->invalidate();
        Auth::guard('web')->login($user);
        $request->session()->regenerate(true);
        Finax::startSession($connection, $claims['mfa']);
        $this->audit($connection, 'sso_login', ['finax_user_id' => $claims['sub']], $user);

        return redirect($claims['to']);
    }

    /** @param  array<string, mixed>  $properties */
    private function audit(FinaxConnection $connection, string $event, array $properties, ?User $user = null): void
    {
        activity('auth')->tap(fn ($activity) => $activity->tenant_id = $connection->tenant_id)
            ->causedBy($user)->withProperties($properties + ['channel' => 'finax'])->event($event)->log($event);
    }
}
