<?php

namespace App\Filament\App\Resources\Users;

use App\Filament\App\Resources\Users\Pages\CreateUser;
use App\Filament\App\Resources\Users\Pages\EditUser;
use App\Filament\App\Resources\Users\Pages\ListUsers;
use App\Filament\Support\TenantResource;
use App\Models\User;
use App\Support\Permissions;
use App\Support\Tenancy\CurrentTenant;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rules\Password;
use Spatie\Permission\Models\Role;
use UnitEnum;

class UserResource extends TenantResource
{
    protected static ?string $model = User::class;

    protected static string $permission = 'users';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedUsers;

    protected static string|UnitEnum|null $navigationGroup = 'İdarəetmə';

    protected static ?int $navigationSort = 10;

    protected static ?string $recordTitleAttribute = 'name';

    public static function getModelLabel(): string
    {
        return __('İstifadəçi');
    }

    public static function getPluralModelLabel(): string
    {
        return __('İstifadəçilər');
    }

    public static function getEloquentQuery(): Builder
    {
        return User::query()
            ->ofTenant(app(CurrentTenant::class)->id())
            ->with('roles');
    }

    /** @return array<string, string> */
    public static function roleOptions(): array
    {
        $labels = collect(Permissions::roleTemplates())->map(fn ($t) => $t['label']);

        return Role::query()
            ->where('tenant_id', app(CurrentTenant::class)->id())
            ->orderBy('name')
            ->pluck('name', 'name')
            ->map(fn ($name) => $labels[$name] ?? $name)
            ->all();
    }

    public static function actorIsAdmin(): bool
    {
        return (bool) auth()->user()?->hasRole('admin');
    }

    /** Non-admins may not touch administrator accounts (password, 2FA, roles, delete). */
    public static function canManageUser(?Model $target): bool
    {
        return $target === null || static::actorIsAdmin() || ! $target->hasRole('admin');
    }

    /**
     * Roles the current user may hand out: never more than they hold themselves,
     * and "admin" only by an admin.
     *
     * @return array<string, string>
     */
    public static function assignableRoleOptions(): array
    {
        if (static::actorIsAdmin()) {
            return static::roleOptions();
        }

        $own = auth()->user()?->getAllPermissions()->pluck('name')->all() ?? [];
        $roles = Role::query()->with('permissions')->where('tenant_id', app(CurrentTenant::class)->id())->get()->keyBy('name');

        return collect(static::roleOptions())
            ->filter(fn ($label, $name) => $name !== 'admin'
                && $roles->get($name)?->permissions->pluck('name')->diff($own)->isEmpty())
            ->all();
    }

    /** @param  list<string>  $requested */
    public static function grantableRoles(array $requested): array
    {
        return array_values(array_intersect($requested, array_keys(static::assignableRoleOptions())));
    }

    public static function canEdit(Model $record): bool
    {
        return parent::canEdit($record) && static::canManageUser($record);
    }

    public static function canDelete(Model $record): bool
    {
        return parent::canDelete($record) && static::canManageUser($record) && ! $record->is(auth()->user());
    }

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            Section::make(__('Hesab'))
                ->columns(2)
                ->schema([
                    TextInput::make('name')->label(__('Ad, soyad'))->required()->maxLength(120),
                    TextInput::make('email')->label(__('E-poçt'))->email()->required()->maxLength(190)->autocomplete('off')
                        ->unique(table: 'users', column: 'email', ignoreRecord: true),
                    TextInput::make('phone')->label(__('Telefon'))->tel()->maxLength(32),
                    Select::make('locale')->label(__('Dil'))
                        ->options(['az' => 'Azərbaycan', 'ru' => 'Русский', 'en' => 'English']),
                    TextInput::make('password')->label(__('Şifrə'))->password()->revealable()->autocomplete('new-password')
                        ->required(fn (string $operation) => $operation === 'create')
                        ->rule(Password::defaults())
                        ->dehydrated(fn (?string $state) => filled($state))
                        ->helperText(fn (string $operation) => $operation === 'edit' ? __('Dəyişmək istəmirsinizsə boş saxlayın.') : null),
                    Toggle::make('is_active')->label(__('Aktiv'))->default(true)
                        ->disabled(fn (?Model $record) => $record?->is(auth()->user())),
                ])->columnSpanFull(),
            Section::make(__('Rollar'))
                ->schema([
                    Select::make('role_names')->label(__('Rollar'))
                        ->multiple()
                        ->options(fn (?Model $record) => $record?->is(auth()->user()) ? static::roleOptions() : static::assignableRoleOptions())
                        ->disabled(fn (?Model $record) => $record?->is(auth()->user()))
                        ->helperText(fn (?Model $record) => $record?->is(auth()->user()) ? __('Öz rollarınızı dəyişə bilməzsiniz.') : null)
                        ->required(fn (?Model $record) => ! $record?->is(auth()->user())),
                ])->columnSpanFull(),
        ]);
    }

    public static function table(Table $table): Table
    {
        $roleLabels = fn () => static::roleOptions();

        return $table
            ->columns([
                TextColumn::make('name')->label(__('Ad'))->searchable()->sortable()
                    ->description(fn (User $record) => $record->email),
                TextColumn::make('phone')->label(__('Telefon'))->toggleable(),
                TextColumn::make('roles.name')->label(__('Rollar'))->badge()
                    ->formatStateUsing(fn (string $state) => $roleLabels()[$state] ?? $state),
                IconColumn::make('is_active')->label(__('Aktiv'))->boolean(),
                IconColumn::make('app_authentication_secret')->label('2FA')->boolean()
                    ->getStateUsing(fn (User $record) => filled($record->app_authentication_secret)),
                TextColumn::make('last_login_at')->label(__('Son giriş'))->dateTime('d.m.Y H:i')->sortable()
                    ->description(fn (User $record) => $record->last_login_ip),
            ])
            ->filters([
                SelectFilter::make('role')->label(__('Rol'))
                    ->options(fn () => static::roleOptions())
                    ->query(fn (Builder $query, array $data) => $query->when($data['value'] ?? null,
                        fn (Builder $q, string $role) => $q->whereHas('roles', fn (Builder $r) => $r->where('name', $role)))),
                TernaryFilter::make('is_active')->label(__('Aktiv')),
            ])
            ->recordActions([
                EditAction::make(),
                ActionGroup::make([
                    Action::make('resetMfa')->label(__('2FA-nı sıfırla'))
                        ->icon(Heroicon::OutlinedShieldExclamation)
                        ->requiresConfirmation()
                        ->visible(fn (User $record) => filled($record->app_authentication_secret) && static::canPermission('update') && static::canManageUser($record))
                        ->action(function (User $record) {
                            $record->forceFill(['app_authentication_secret' => null, 'app_authentication_recovery_codes' => null])->save();
                            activity('security')->performedOn($record)->event('mfa_reset')->log('mfa_reset');
                            Notification::make()->title(__('2FA sıfırlandı'))->success()->send();
                        }),
                    Action::make('revokeSessions')->label(__('Bütün sessiyaları bağla'))
                        ->icon(Heroicon::OutlinedArrowRightStartOnRectangle)
                        ->requiresConfirmation()
                        ->visible(fn (User $record) => static::canPermission('update') && static::canManageUser($record))
                        ->action(function (User $record) {
                            static::revokeAccess($record);
                            Notification::make()->title(__('Sessiyalar və mobil tokenlər ləğv edildi'))->success()->send();
                        }),
                    DeleteAction::make()
                        ->hidden(fn (User $record) => ! static::canDelete($record))
                        ->after(fn (User $record) => static::revokeAccess($record)),
                ]),
            ])
            ->defaultSort('name');
    }

    public static function revokeAccess(User $user): void
    {
        DB::table('sessions')->where('user_id', $user->id)->delete();
        $user->tokens()->delete();
        $user->forceFill(['remember_token' => null])->saveQuietly();
        activity('security')->performedOn($user)->event('access_revoked')->log('access_revoked');
    }

    public static function getPages(): array
    {
        return [
            'index' => ListUsers::route('/'),
            'create' => CreateUser::route('/create'),
            'edit' => EditUser::route('/{record}/edit'),
        ];
    }
}
