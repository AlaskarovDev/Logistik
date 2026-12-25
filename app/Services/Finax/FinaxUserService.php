<?php

namespace App\Services\Finax;

use App\Filament\App\Resources\Users\UserResource;
use App\Models\User;
use App\Services\DriverAccountService;
use App\Services\TenantProvisioner;
use App\Support\Tenancy\CurrentTenant;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use OverflowException;
use Spatie\Permission\Models\Role;

/**
 * Maps Finax users to accounts of the current tenant.
 *
 * "Managed" accounts were created by SSO: Finax owns their name, e-mail and
 * role. Accounts made by hand can be linked, but are never changed here.
 *
 * @phpstan-type FinaxUser array{sub: int, email: string, name: string, role?: string|null, admin: bool, locale?: string|null}
 */
class FinaxUserService
{
    public function __construct(private CurrentTenant $current, private TenantProvisioner $provisioner, private DriverAccountService $limits)
    {
    }

    /**
     * The account this Finax user may sign in to, or null when there is none yet.
     *
     * @param  FinaxUser  $data
     */
    public function find(array $data): ?User
    {
        $tenantId = $this->current->getOrFail()->id;
        $user = User::query()->withTrashed()->ofTenant($tenantId)->where('finax_user_id', $data['sub'])->first();

        if ($user === null) {
            $matches = $this->withEmail($data['email']);
            if ($matches->contains(fn (User $u) => $u->tenant_id !== $tenantId || $u->is_platform_admin) || $matches->count() > 1) {
                throw $this->emailTaken();
            }
            $user = $matches->first();
            if ($user !== null && ! $user->finax_managed && $user->finax_user_id !== null) {
                throw new FinaxDenied('already_linked', __('Bu e-poçtla olan hesab başqa Finax istifadəçisinə bağlıdır.'));
            }
        }

        if ($user === null) {
            return null;
        }
        if ($user->trashed()) {
            throw new FinaxDenied('account_deleted', __('Hesabınız Logistic-də silinib. Şirkətinizin administratoruna müraciət edin.'));
        }
        if ($user->is_platform_admin) {
            throw $this->emailTaken();
        }
        // Checked at every sign-in: a Finax user who is no longer an admin must not enter a hand-made admin account.
        if (! $user->finax_managed && ! $data['admin'] && $user->hasRole('admin')) {
            throw new FinaxDenied('admin_required', __('Bu e-poçt Logistic-də administrator hesabıdır. Ona yalnız Finax administratoru daxil ola bilər.'));
        }

        return $user;
    }

    /**
     * Creates the account, or brings a found one up to date.
     *
     * @param  FinaxUser  $data
     */
    public function save(?User $user, array $data): User
    {
        if ($user !== null && ! $user->finax_managed) {
            $this->assertNoEscalation($data);
            if ($user->finax_user_id !== $data['sub']) {
                $user->forceFill(['finax_user_id' => $data['sub']])->save();
                activity('security')->performedOn($user)->event('finax_account_linked')->withProperties(['finax_user_id' => $data['sub']])->log('finax_account_linked');
            }

            return $user;
        }

        $role = $this->checkedRole($data);
        $email = Str::lower($data['email']);
        if ($this->withEmail($email)->contains(fn (User $u) => $u->isNot($user))) {
            throw $this->emailTaken();
        }

        return DB::transaction(function () use ($user, $data, $role, $email) {
            if ($user === null) {
                try {
                    $this->limits->assertUserLimit();
                } catch (OverflowException $e) {
                    throw new FinaxDenied('user_limit', $e->getMessage());
                }
                $user = $this->provisioner->createUser($this->current->getOrFail(), [
                    'name' => $data['name'], 'email' => $email, 'password' => Str::random(64),
                ]);
                $user->finax_managed = true;
            }

            $user->forceFill(['finax_user_id' => $data['sub'], 'name' => $data['name'], 'email' => $email]);
            if (isset($data['locale'])) {
                $user->locale = $data['locale'];
            }
            $user->save();

            $before = $user->roles()->pluck('name')->all();
            if ($before !== [$role]) {
                $user->syncRoles([$role]);
                activity('security')->performedOn($user)->event('roles_changed')
                    ->withProperties(['from' => $before, 'to' => [$role], 'by' => 'finax'])->log('roles_changed');
            }

            return $user;
        });
    }

    /**
     * Applies the FULL list of Finax users. Only managed accounts change; new
     * ones are not created here, they appear at the first sign-in.
     *
     * @param  list<array{sub: int, email: string, name: string, role?: string|null, admin: bool, active: bool}>  $list
     * @return array{updated: int, disabled: int, pending: int, errors: list<array{sub: int, code: string, message: string}>}
     */
    public function sync(array $list): array
    {
        $tenantId = $this->current->getOrFail()->id;
        $result = ['updated' => 0, 'disabled' => 0, 'pending' => 0, 'errors' => []];
        $keep = [];

        foreach ($list as $data) {
            if (! $data['active']) {
                continue; // not in $keep, so switched off below
            }
            $user = null;
            try {
                $user = $this->find($data);
                if ($user === null) {
                    $result['pending']++;
                } elseif ($user->finax_managed) {
                    $keep[] = $user->id;
                    $this->save($user, $data);
                    if (! $user->is_active && $user->finax_disabled_at !== null) {
                        $user->forceFill(['is_active' => true, 'finax_disabled_at' => null])->save();
                    }
                    $result['updated']++;
                }
            } catch (FinaxDenied $e) {
                $result['errors'][] = ['sub' => $data['sub'], 'code' => $e->reason, 'message' => $e->getMessage()];
                if ($user?->finax_managed) {
                    UserResource::revokeAccess($user); // must not go on with the old rights; the next sign-in is checked again
                }
            }
        }

        User::query()->ofTenant($tenantId)->where('finax_managed', true)->where('is_active', true)->get()
            ->reject(fn (User $user) => in_array($user->id, $keep, true))
            ->each(function (User $user) use (&$result) {
                $user->forceFill(['is_active' => false, 'finax_disabled_at' => now()])->save();
                UserResource::revokeAccess($user);
                $result['disabled']++;
            });

        // Hand-made accounts stay as they are, but forget a Finax user that no longer exists.
        User::query()->ofTenant($tenantId)->where('finax_managed', false)->whereNotNull('finax_user_id')
            ->whereNotIn('finax_user_id', array_column($list, 'sub'))->toBase()->update(['finax_user_id' => null]);

        return $result;
    }

    /** @return \Illuminate\Database\Eloquent\Collection<int, User> accounts of every tenant: e-mails are globally unique */
    private function withEmail(string $email): \Illuminate\Database\Eloquent\Collection
    {
        return User::query()->withTrashed()->whereRaw('lower(email) = ?', [Str::lower($email)])->get();
    }

    /** @param  FinaxUser  $data */
    private function assertNoEscalation(array $data): void
    {
        if (($data['role'] ?? null) === 'admin' && ! $data['admin']) {
            throw new FinaxDenied('role_denied', __('Administrator rolu yalnız Finax administratoruna verilə bilər.'));
        }
    }

    /** @param  FinaxUser  $data */
    private function checkedRole(array $data): string
    {
        $this->assertNoEscalation($data);
        $role = (string) ($data['role'] ?? '');
        if (! Role::query()->where('tenant_id', $this->current->getOrFail()->id)->where('guard_name', 'web')->where('name', $role)->exists()) {
            throw new FinaxDenied('role_unknown', __('Sizə verilmiş rol Logistic-də yoxdur. Administrator Finax-da rolunuzu yeniləməlidir.'));
        }

        return $role;
    }

    private function emailTaken(): FinaxDenied
    {
        return new FinaxDenied('email_taken', __('Bu e-poçtla Logistic-ə daxil olmaq mümkün deyil. Administratora müraciət edin.'));
    }
}
