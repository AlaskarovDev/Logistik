<?php

namespace App\Http\Controllers\Finax;

use App\Filament\App\Resources\Users\UserResource;
use App\Http\Controllers\Api\V1\ApiController;
use App\Models\FinaxConnection;
use App\Models\Warehouse;
use App\Services\Finax\FinaxDenied;
use App\Services\Finax\FinaxLinkService;
use App\Services\Finax\FinaxUserService;
use App\Support\Tenancy\CurrentTenant;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Pairing, status and user sync, called by the Finax server. */
class ConnectController extends ApiController
{
    public function pair(Request $request, FinaxLinkService $links): JsonResponse
    {
        $data = $request->validate([
            'code' => ['required', 'string', 'max:40'],
            'finax_url' => ['required', 'string', 'url:http,https', 'max:255'],
            'hook_url' => ['required', 'string', 'url:http,https', 'max:500'],
            'firm' => ['required', 'string', 'max:190'],
            'voen' => ['nullable', 'string', 'max:32'],
        ]);

        return $this->answer(fn () => response()->json(['data' => $links->pair($data)], 201));
    }

    public function status(Request $request, CurrentTenant $current): JsonResponse
    {
        return $this->answer(function () use ($request, $current) {
            $this->connection($request);
            $tenant = $current->getOrFail();

            return response()->json(['data' => [
                'tenant' => ['name' => $tenant->name],
                'modules' => array_values($tenant->modules ?? []),
                'roles' => UserResource::roleOptions(),
                'app_url' => FinaxLinkService::appUrl(),
                'warehouses' => Warehouse::query()->where('is_active', true)->orderBy('code')->get(['code', 'name'])
                    ->map(fn (Warehouse $w) => ['code' => $w->code, 'name' => $w->name])->all(),
            ]]);
        });
    }

    public function unlink(Request $request, FinaxLinkService $links): JsonResponse
    {
        return $this->answer(function () use ($request, $links) {
            $links->unlink($this->connection($request));

            return response()->json(['data' => ['linked' => false]]);
        });
    }

    public function users(Request $request, FinaxUserService $users): JsonResponse
    {
        return $this->answer(function () use ($request, $users) {
            $this->connection($request);
            // An empty list would lock everybody out; Finax always has at least one administrator.
            $data = $request->validate([
                'users' => ['required', 'array', 'list', 'min:1', 'max:2000'],
                'users.*.sub' => ['required', 'integer', 'min:1', 'distinct'],
                'users.*.email' => ['required', 'email', 'max:190'],
                'users.*.name' => ['required', 'string', 'max:120'],
                'users.*.role' => ['nullable', 'string', 'max:120'],
                'users.*.admin' => ['required', 'boolean'],
                'users.*.active' => ['required', 'boolean'],
            ]);
            $list = array_map(fn (array $u) => [
                'sub' => (int) $u['sub'], 'admin' => (bool) $u['admin'], 'active' => (bool) $u['active'],
            ] + $u, $data['users']);

            $result = $users->sync($list);
            $this->log($request, 'finax.users', 'user', null, $result['errors'] ? 'error' : 'ok', 200,
                "updated={$result['updated']} disabled={$result['disabled']} pending={$result['pending']} errors=".count($result['errors']));

            return response()->json(['data' => $result]);
        });
    }

    /** Only the key that was issued at pairing may manage the link, not any key with the same scope. */
    private function connection(Request $request): FinaxConnection
    {
        return FinaxConnection::query()->where('is_active', true)->where('api_client_id', $this->client($request)->id)->first()
            ?? throw new FinaxDenied('not_linked', __('Bu açar Finax əlaqəsinə aid deyil.'));
    }

    /** @param  Closure(): JsonResponse  $handler */
    private function answer(Closure $handler): JsonResponse
    {
        try {
            return $handler()->header('Cache-Control', 'no-store');
        } catch (FinaxDenied $e) {
            return response()->json(['error' => ['code' => $e->reason, 'message' => $e->getMessage()]], $e->status);
        }
    }
}
