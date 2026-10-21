<?php

namespace App\Http\Middleware;

use App\Support\Tenancy\CurrentTenant;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Activates the authenticated user's tenant for the rest of the request and
 * rejects users whose account or company licence is no longer valid.
 */
class ResolveTenant
{
    public function __construct(private CurrentTenant $current)
    {
    }

    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if ($user === null) {
            return $next($request);
        }

        $tenant = $user->tenant;

        if (! $user->is_active || $tenant === null || ! $tenant->isLicenseValid()) {
            abort(403, __('Hesab və ya şirkət lisenziyası aktiv deyil.'));
        }

        $this->current->set($tenant);
        app()->setLocale($user->locale ?: $tenant->locale ?: config('app.locale'));

        return $next($request);
    }
}
