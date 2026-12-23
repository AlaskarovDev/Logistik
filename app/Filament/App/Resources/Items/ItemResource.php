<?php

namespace App\Filament\App\Resources\Items;

use App\Filament\App\Resources\Items\Pages\CreateItem;
use App\Filament\App\Resources\Items\Pages\EditItem;
use App\Filament\App\Resources\Items\Pages\ListItems;
use App\Filament\App\Resources\Items\RelationManagers\UnitsRelationManager;
use App\Filament\Support\TenantResource;
use App\Models\Item;
use App\Support\Tenancy\CurrentTenant;
use BackedEnum;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Actions\ForceDeleteAction;
use Filament\Actions\RestoreAction;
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

class ItemResource extends TenantResource
{
    protected static ?string $model = Item::class;

    protected static string $permission = 'items';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedCube;

    protected static string|UnitEnum|null $navigationGroup = 'Kataloq';

    protected static ?int $navigationSort = 30;

    protected static ?string $recordTitleAttribute = 'name';

    public static function getModelLabel(): string
    {
        return __('Məhsul');
    }

    public static function getPluralModelLabel(): string
    {
        return __('Məhsullar');
    }

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()->withoutGlobalScope(SoftDeletingScope::class);
    }

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            Section::make(__('Əsas'))
                ->columns(3)
                ->schema([
                    TextInput::make('sku')->label(__('Kod (SKU)'))->required()->maxLength(80)
                        ->unique(table: 'items', column: 'sku', ignoreRecord: true,
                            modifyRuleUsing: fn (Unique $rule) => $rule->where('tenant_id', app(CurrentTenant::class)->id())),
                    TextInput::make('name')->label(__('Ad'))->required()->maxLength(255)->columnSpan(2),
                    TextInput::make('barcode')->label(__('Barkod'))->maxLength(64),
                    TextInput::make('category')->label(__('Kateqoriya'))->maxLength(120),
                    TextInput::make('brand')->label(__('Brend'))->maxLength(120),
                ])->columnSpanFull(),

            Section::make(__('Vahid, ölçü və qiymət'))
                ->columns(3)
                ->schema([
                    TextInput::make('unit')->label(__('Əsas vahid'))->required()->maxLength(20)->default('ədəd'),
                    TextInput::make('weight_kg')->label(__('Çəki (kq)'))->numeric()->minValue(0)->default(0),
                    TextInput::make('volume_m3')->label(__('Həcm (m³)'))->numeric()->minValue(0)->default(0),
                    TextInput::make('price')->label(__('Qiymət'))->numeric()->minValue(0),
                    TextInput::make('vat_rate')->label(__('ƏDV (%)'))->numeric()->minValue(0)->maxValue(100),
                    TextInput::make('qty_per_pallet')->label(__('Bir paletdə (əsas vahid)'))->numeric()->gt(0)
                        ->helperText(__('Planlamada palet sayını hesablamaq üçün')),
                    TextInput::make('shelf_life_days')->label(__('Saxlanma müddəti (gün)'))->numeric()->minValue(0),
                ])->columnSpanFull(),

            Section::make(__('İzləmə'))
                ->columns(4)
                ->schema([
                    Toggle::make('track_lots')->label(__('Partiya (lot)')),
                    Toggle::make('track_expiry')->label(__('Son istifadə tarixi')),
                    Toggle::make('track_serials')->label(__('Seriya nömrəsi')),
                    Toggle::make('requires_cold')->label(__('Soyuducu maşın tələb edir')),
                    Toggle::make('is_active')->label(__('Aktiv'))->default(true),
                ])->columnSpanFull(),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('sku')->label(__('SKU'))->searchable()->sortable(),
                TextColumn::make('name')->label(__('Ad'))->searchable()->sortable(),
                TextColumn::make('barcode')->label(__('Barkod'))->searchable()->toggleable(),
                TextColumn::make('category')->label(__('Kateqoriya'))->sortable()->toggleable(),
                TextColumn::make('unit')->label(__('Vahid')),
                TextColumn::make('weight_kg')->label(__('Çəki (kq)'))->numeric(3)->sortable(),
                IconColumn::make('is_active')->label(__('Aktiv'))->boolean(),
            ])
            ->filters([
                SelectFilter::make('category')->label(__('Kateqoriya'))
                    ->options(fn () => Item::query()->whereNotNull('category')->distinct()->orderBy('category')->pluck('category', 'category')->all()),
                TernaryFilter::make('is_active')->label(__('Aktiv')),
                TrashedFilter::make(),
            ])
            ->recordActions([
                EditAction::make(),
                DeleteAction::make(),
                RestoreAction::make(),
                ForceDeleteAction::make(),
            ])
            ->defaultSort('name');
    }

    public static function getRelations(): array
    {
        return [UnitsRelationManager::class];
    }

    public static function getPages(): array
    {
        return [
            'index' => ListItems::route('/'),
            'create' => CreateItem::route('/create'),
            'edit' => EditItem::route('/{record}/edit'),
        ];
    }
}
