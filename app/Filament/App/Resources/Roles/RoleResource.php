<?php

namespace App\Filament\App\Resources\Roles;

use App\Filament\App\Resources\Roles\Pages\CreateRole;
use App\Filament\App\Resources\Roles\Pages\EditRole;
use App\Filament\App\Resources\Roles\Pages\ListRoles;
use App\Filament\Support\TenantResource;
use App\Support\Modules;
use App\Support\Permissions;
use App\Support\Tenancy\CurrentTenant;
use BackedEnum;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\CheckboxList;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\Rules\Unique;
use Spatie\Permission\Models\Role;
use UnitEnum;

class RoleResource extends TenantResource
{
    protected static ?string $model = Role::class;

    protected static string $permission = 'roles';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedShieldCheck;

    protected static string|UnitEnum|null $navigationGroup = 'İdarəetmə';

    protected static ?int $navigationSort = 20;

    protected const ABILITY_MAP = [
        'viewAny' => 'view', 'view' => 'view',
        'create' => 'manage', 'update' => 'manage', 'delete' => 'manage', 'deleteAny' => 'manage',
    ];

    public static function getModelLabel(): string
    {
        return __('Rol');
    }

    public static function getPluralModelLabel(): string
    {
        return __('Rollar və icazələr');
    }

    public static function getEloquentQuery(): Builder
    {
        return Role::query()
            ->where('tenant_id', app(CurrentTenant::class)->id() ?? 0)
            ->withCount(['users', 'permissions']);
    }

    public static function isSystemRole(?Model $record): bool
    {
        return $record?->name === 'admin';
    }

    public static function label(string $name): string
    {
        return Permissions::roleTemplates()[$name]['label'] ?? $name;
    }

    /** Field name holding the checked actions of one catalog resource. */
    public static function field(string $resource): string
    {
        return 'perm_'.$resource;
    }

    /** @return array<string, array{module: string, label: string, actions: array<string, string>}> */
    public static function visibleCatalog(): array
    {
        $tenant = app(CurrentTenant::class)->get();

        return array_filter(Permissions::catalog(), fn ($def) => $tenant?->hasModule($def['module']));
    }

    public static function form(Schema $schema): Schema
    {
        $sections = [];
        $byModule = collect(static::visibleCatalog())->groupBy(fn ($def) => $def['module'], preserveKeys: true);

        foreach ($byModule as $module => $resources) {
            $sections[] = Section::make(Modules::labels()[$module] ?? $module)
                ->collapsible()
                ->columns(3)
                ->schema(collect($resources)->map(fn ($def, $resource) => CheckboxList::make(static::field($resource))
                    ->label($def['label'])
                    ->options($def['actions'])
                    ->bulkToggleable()
                    ->disabled(fn (?Model $record) => static::isSystemRole($record))
                )->values()->all())
                ->columnSpanFull();
        }

        return $schema->components([
            Section::make()->schema([
                TextInput::make('name')->label(__('Rolun adı'))->required()->maxLength(60)
                    ->disabled(fn (?Model $record) => static::isSystemRole($record))
                    ->unique(table: 'roles', column: 'name', ignoreRecord: true,
                        modifyRuleUsing: fn (Unique $rule) => $rule->where('tenant_id', app(CurrentTenant::class)->id())->where('guard_name', 'web')),
            ])->columnSpanFull(),
            ...$sections,
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('name')->label(__('Rol'))->searchable()
                    ->formatStateUsing(fn (string $state) => static::label($state)),
                TextColumn::make('permissions_count')->label(__('İcazə sayı')),
                TextColumn::make('users_count')->label(__('İstifadəçi sayı')),
            ])
            ->recordActions([
                EditAction::make(),
                DeleteAction::make()->hidden(fn (Model $record) => static::isSystemRole($record) || $record->users_count > 0),
            ]);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListRoles::route('/'),
            'create' => CreateRole::route('/create'),
            'edit' => EditRole::route('/{record}/edit'),
        ];
    }

    /**
     * Pull the perm_* fields out of form data and return the permission names,
     * restricted to resources the tenant is licensed for.
     *
     * @param  array<string, mixed>  $data
     * @return list<string>
     */
    public static function extractPermissions(array &$data): array
    {
        $names = [];
        // A non-admin can only hand out permissions they hold themselves.
        $own = auth()->user()?->hasRole('admin') ? null : (auth()->user()?->getAllPermissions()->pluck('name')->all() ?? []);
        foreach (static::visibleCatalog() as $resource => $def) {
            $checked = (array) ($data[static::field($resource)] ?? []);
            unset($data[static::field($resource)]);
            foreach (array_intersect($checked, array_keys($def['actions'])) as $action) {
                if ($own === null || in_array("{$resource}.{$action}", $own, true)) {
                    $names[] = "{$resource}.{$action}";
                }
            }
        }

        return $names;
    }
}
