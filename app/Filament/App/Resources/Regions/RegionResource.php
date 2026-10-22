<?php

namespace App\Filament\App\Resources\Regions;

use App\Filament\App\Resources\Regions\Pages\CreateRegion;
use App\Filament\App\Resources\Regions\Pages\EditRegion;
use App\Filament\App\Resources\Regions\Pages\ListRegions;
use App\Filament\Support\TenantResource;
use App\Models\Region;
use App\Models\User;
use App\Models\Warehouse;
use App\Support\Tenancy\CurrentTenant;
use BackedEnum;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\ColorPicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\ColorColumn;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rules\Unique;
use UnitEnum;

class RegionResource extends TenantResource
{
    protected static ?string $model = Region::class;

    protected static string $permission = 'regions';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedRectangleGroup;

    protected static string|UnitEnum|null $navigationGroup = 'Kataloq';

    protected static ?int $navigationSort = 15;

    protected static ?string $recordTitleAttribute = 'name';

    public static function getModelLabel(): string
    {
        return __('Region');
    }

    public static function getPluralModelLabel(): string
    {
        return __('Regionlar');
    }

    /** @return array<int, string> users of the current tenant */
    public static function userOptions(): array
    {
        return User::query()->ofTenant(app(CurrentTenant::class)->id())->orderBy('name')->pluck('name', 'id')->all();
    }

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            Section::make()->columns(2)->schema([
                TextInput::make('code')->label(__('Kod'))->required()->maxLength(30)
                    ->helperText(__('ERP-dəki region kodu (məs. LL, GE).'))
                    ->unique(table: 'regions', column: 'code', ignoreRecord: true,
                        modifyRuleUsing: fn (Unique $rule) => $rule->where('tenant_id', app(CurrentTenant::class)->id())),
                TextInput::make('name')->label(__('Ad'))->required()->maxLength(120),
                Select::make('warehouse_id')->label(__('Anbar (marşrutun başlanğıcı)'))
                    ->options(fn () => Warehouse::query()->orderBy('name')->pluck('name', 'id')),
                ColorPicker::make('color')->label(__('Rəng'))->default('#2563eb'),
                TextInput::make('sort')->label(__('Sıra'))->numeric()->minValue(0)->default(0),
                Toggle::make('is_active')->label(__('Aktiv'))->default(true)->inline(false),
                Select::make('user_ids')->label(__('İstifadəçilər'))->multiple()->searchable()
                    ->options(fn () => static::userOptions())->dehydrated(false)
                    ->helperText(__('Qrup yaradarkən bu region həmin istifadəçilər üçün təklif olunur.')),
                Select::make('default_user_ids')->label(__('Default region olan istifadəçilər'))->multiple()->searchable()
                    ->options(fn () => static::userOptions())->dehydrated(false),
            ])->columnSpanFull(),
        ]);
    }

    /** Sync the pivot from the two non-dehydrated selects (tenant users only). */
    public static function syncUsers(Region $region, array $state): void
    {
        $allowed = array_keys(static::userOptions());
        $defaults = array_values(array_intersect(array_map('intval', $state['default_user_ids'] ?? []), $allowed));
        $users = array_values(array_unique([...array_intersect(array_map('intval', $state['user_ids'] ?? []), $allowed), ...$defaults]));

        $region->users()->sync(collect($users)->mapWithKeys(fn ($id) => [$id => ['is_default' => in_array($id, $defaults, true)]])->all());
        if ($defaults !== []) {
            // A user has a single default region.
            DB::table('region_user')->whereIn('user_id', $defaults)->where('region_id', '!=', $region->id)->update(['is_default' => false]);
        }
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                ColorColumn::make('color')->label(''),
                TextColumn::make('code')->label(__('Kod'))->searchable()->weight('bold'),
                TextColumn::make('name')->label(__('Ad'))->searchable(),
                TextColumn::make('warehouse.name')->label(__('Anbar'))->placeholder('—'),
                TextColumn::make('users_count')->label(__('İstifadəçi'))->counts('users'),
                IconColumn::make('is_active')->label(__('Aktiv'))->boolean(),
            ])
            ->recordActions([EditAction::make(), DeleteAction::make()])
            ->defaultSort('sort');
    }

    public static function getPages(): array
    {
        return [
            'index' => ListRegions::route('/'),
            'create' => CreateRegion::route('/create'),
            'edit' => EditRegion::route('/{record}/edit'),
        ];
    }
}
