<?php

namespace App\Http\Middleware;

use App\Models\ApiClient;
use App\Support\Modules;
use App\Support\Tenancy\CurrentTenant;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Authenticates ERP/integration calls with an API key
 * ("Authorization: Bearer qsl_..." or "X-Api-Key: qsl_...") and enforces
 * the route's scope, e.g. ->middleware('api.client:orders:write').
 */
class AuthenticateApiClient
{
    public function __construct(private CurrentTenant $current)
    {
    }

    public function handle(Request $request, Closure $next, ?string $scope = null): Response
    {
        $key = $request->header('X-Api-Key') ?: $request->bearerToken();
        $client = $key ? ApiClient::findByKey($key) : null;

        if ($client === null) {
            return $this->error(401, 'unauthenticated', __('API açarı etibarsızdır.'));
        }

        $tenant = $client->tenant;
        if (! $client->isUsable($request->ip()) || $tenant === null || ! $tenant->hasModule(Modules::INTEGRATIONS)) {
            return $this->error(403, 'forbidden', __('API açarı aktiv deyil, IP icazəli deyil və ya inteqrasiya modulu lisenziyada yoxdur.'));
        }

        if ($scope !== null && ! $client->hasScope($scope)) {
            return $this->error(403, 'insufficient_scope', __('Bu əməliyyat üçün ":s" icazəsi lazımdır.', ['s' => $scope]));
        }

        $this->current->set($tenant);
        $request->attributes->set('api_client_id', $client->id);
        $request->attributes->set('api_client', $client);

        if ($client->last_used_at === null || $client->last_used_at->lt(now()->subMinute())) {
            $client->forceFill(['last_used_at' => now(), 'last_used_ip' => $request->ip()])->saveQuietly();
        }

        return $next($request);
    }

    private function error(int $status, string $code, string $message): Response
    {
        return response()->json(['error' => ['code' => $code, 'message' => $message]], $status);
    }
}
