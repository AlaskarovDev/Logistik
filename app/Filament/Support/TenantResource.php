<?php

namespace App\Filament\Support;

use Filament\Resources\Resource;
use Illuminate\Auth\Access\Response;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Gate;
use UnitEnum;

/**
 * Base for every resource in the tenant panel. Each Filament ability is
 * mapped to a catalog permission ("<resource>.<action>"); anything that is
 * not mapped is denied. Never relies on Filament's "no policy = allow".
 */
abstract class TenantResource extends Resource
{
    /** Permission resource key from App\Support\Permissions::catalog(). */
    protected static string $permission;

    /** @var array<string, string> Filament ability => catalog action */
    protected const ABILITY_MAP = [
        'viewAny' => 'view',
        'view' => 'view',
        'create' => 'create',
        'replicate' => 'create',
        'update' => 'update',
        'reorder' => 'update',
        'delete' => 'delete',
        'deleteAny' => 'delete',
        'forceDelete' => 'delete',
        'forceDeleteAny' => 'delete',
        'restore' => 'delete',
        'restoreAny' => 'delete',
    ];

    public static function getAuthorizationResponse(string|UnitEnum $action, ?Model $record = null): Response
    {
        $action = $action instanceof UnitEnum ? $action->name : $action;
        $mapped = static::ABILITY_MAP[$action] ?? $action;

        return Gate::allows(static::$permission.'.'.$mapped)
            ? Response::allow()
            : Response::deny();
    }

    public static function canPermission(string $action): bool
    {
        return Gate::allows(static::$permission.'.'.$action);
    }
}
