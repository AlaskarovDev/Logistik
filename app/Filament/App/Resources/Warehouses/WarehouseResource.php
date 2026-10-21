<?php

namespace App\Filament\App\Resources\Warehouses;

use App\Enums\WarehouseType;
use App\Filament\App\Resources\Warehouses\Pages\CreateWarehouse;
use App\Filament\App\Resources\Warehouses\Pages\EditWarehouse;
use App\Filament\App\Resources\Warehouses\Pages\ListWarehouses;
use App\Filament\Support\TenantResource;
use App\Models\Warehouse;
use App\Support\Tenancy\CurrentTenant;
use BackedEnum;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Actions\ForceDeleteAction;
use Filament\Actions\RestoreAction;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Filters\TrashedFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\SoftDeletingScope;
use Illuminate\Validation\Rules\Unique;
use UnitEnum;

class WarehouseResource extends TenantResource
{
    protected static ?string $model = Warehouse::class;

    protected static string $permission = 'warehouses';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedBuildingStorefront;

    protected static string|UnitEnum|null $navigationGroup = 'Kataloq';

    protected static ?int $navigationSort = 10;

    protected static ?string $recordTitleAttribute = 'name';

    public static function getModelLabel(): string
    {
        return __('Anbar');
    }

    public static function getPluralModelLabel(): string
    {
        return __('Anbarlar / depolar');
    }

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()->withoutGlobalScope(SoftDeletingScope::class);
    }

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            Section::make()
                ->columns(2)
                ->schema([
                    TextInput::make('code')->label(__('Kod'))->required()->maxLength(50)
                        ->unique(table: 'warehouses', column: 'code', ignoreRecord: true,
                            modifyRuleUsing: fn (Unique $rule) => $rule->where('tenant_id', app(CurrentTenant::class)->id())),
                    TextInput::make('name')->label(__('Ad'))->required()->maxLength(255),
                    Select::make('type')->label(__('Növ'))->options(WarehouseType::class)->required()->default(WarehouseType::Distribution),
                    TextInput::make('phone')->label(__('Telefon'))->tel()->maxLength(32),
                    TextInput::make('address')->label(__('Ünvan'))->maxLength(255),
                    TextInput::make('city')->label(__('Şəhər'))->maxLength(100),
                    TextInput::make('lat')->label(__('Enlik (lat)'))->numeric()->minValue(-90)->maxValue(90),
                    TextInput::make('lng')->label(__('Uzunluq (lng)'))->numeric()->minValue(-180)->maxValue(180),
                    TextInput::make('manager_name')->label(__('Məsul şəxs'))->maxLength(255),
                    Toggle::make('is_active')->label(__('Aktiv'))->default(true),
                ])->columnSpanFull(),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('code')->label(__('Kod'))->searchable()->sortable(),
                TextColumn::make('name')->label(__('Ad'))->searchable()->sortable(),
                TextColumn::make('type')->label(__('Növ'))->badge(),
                TextColumn::make('city')->label(__('Şəhər'))->searchable()->toggleable(),
                IconColumn::make('is_active')->label(__('Aktiv'))->boolean(),
                TextColumn::make('source')->label(__('Mənbə'))->badge()->color('gray')->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                SelectFilter::make('type')->label(__('Növ'))->options(WarehouseType::class),
                TernaryFilter::make('is_active')->label(__('Aktiv')),
                TrashedFilter::make(),
            ])
            ->recordActions([
                EditAction::make(),
                DeleteAction::make(),
                RestoreAction::make(),
                ForceDeleteAction::make(),
            ])
            ->defaultSort('code');
    }

    public static function getPages(): array
    {
        return [
            'index' => ListWarehouses::route('/'),
            'create' => CreateWarehouse::route('/create'),
            'edit' => EditWarehouse::route('/{record}/edit'),
        ];
    }
}
