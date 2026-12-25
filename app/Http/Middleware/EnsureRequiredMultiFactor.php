<?php

namespace App\Http\Middleware;

use App\Models\User;
use App\Support\Finax;
use Closure;
use Filament\Auth\MultiFactor\Http\Middleware\EnsureMultiFactorAuthenticationIsEnabled;
use Filament\Facades\Filament;
use Illuminate\Http\Request;

/**
 * Mandatory two-factor sign-in, decided for the current user on every request.
 * Filament reads its own "isRequired" while routes are registered, when nobody
 * is signed in yet, so a per-user condition there is never true.
 */
class EnsureRequiredMultiFactor extends EnsureMultiFactorAuthenticationIsEnabled
{
    public function handle(Request $request, Closure $next): mixed
    {
        $user = Filament::auth()->user();

        return $user instanceof User && self::requiredFor($user) ? parent::handle($request, $next) : $next($request);
    }

    public static function requiredFor(User $user): bool
    {
        if ($user->is_platform_admin) {
            return true;
        }

        // The second factor was already checked in Finax.
        return $user->tenant?->setting('security.require_mfa') && ! Finax::verifiedMultiFactor();
    }
}
