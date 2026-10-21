<?php

namespace App\Services;

use App\Models\Reason;
use App\Models\Tenant;
use App\Models\User;
use App\Support\Permissions;
use App\Support\Tenancy\CurrentTenant;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

class TenantProvisioner
{
    public function __construct(private CurrentTenant $current)
    {
    }

    /** Create or refresh the global permission rows from the catalog. */
    public function syncPermissions(): int
    {
        $names = Permissions::all();
        foreach ($names as $name) {
            Permission::findOrCreate($name, 'web');
        }

        Permission::query()->where('guard_name', 'web')->whereNotIn('name', $names)->delete();
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        return count($names);
    }

    /**
     * @param  array<string, mixed>  $attributes
     * @param  array{name: string, email: string, password: string}|null  $admin
     */
    public function create(array $attributes, ?array $admin = null): Tenant
    {
        return DB::transaction(function () use ($attributes, $admin) {
            $attributes['slug'] ??= Str::slug($attributes['name']).'-'.Str::lower(Str::random(4));
            $tenant = Tenant::create($attributes);

            $this->seedRoles($tenant);
            $this->seedReasons($tenant);

            if ($admin) {
                $this->createUser($tenant, $admin, ['admin']);
            }

            return $tenant;
        });
    }

    /** Create the template roles for a tenant (idempotent). */
    public function seedRoles(Tenant $tenant): void
    {
        $this->syncPermissions();

        $this->current->runAs($tenant, function () use ($tenant) {
            foreach (Permissions::roleTemplates() as $name => $template) {
                $role = Role::query()->firstOrCreate(
                    ['name' => $name, 'guard_name' => 'web', 'tenant_id' => $tenant->id],
                );

                // Admin always tracks the full catalog; other templates are only
                // filled on first creation so tenant edits are preserved.
                if ($template['permissions'] === '*') {
                    $role->syncPermissions(Permissions::all());
                } elseif ($role->wasRecentlyCreated) {
                    $role->syncPermissions($template['permissions']);
                }
            }
        });

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    /** Default reason codes (idempotent). */
    public function seedReasons(Tenant $tenant): void
    {
        $this->current->runAs($tenant, function () {
            foreach (Reason::defaults() as $kind => $reasons) {
                foreach ($reasons as $sort => [$code, $name]) {
                    Reason::query()->firstOrCreate(['kind' => $kind, 'code' => $code], ['name' => $name, 'sort' => $sort]);
                }
            }
        });
    }

    /**
     * @param  array{name: string, email: string, password: string, phone?: string}  $data
     * @param  list<string>  $roles
     */
    public function createUser(Tenant $tenant, array $data, array $roles = []): User
    {
        $user = new User($data);
        $user->tenant_id = $tenant->id;
        $user->password_changed_at = now();
        $user->save();

        $this->current->runAs($tenant, fn () => $user->syncRoles($roles));

        return $user;
    }
}
