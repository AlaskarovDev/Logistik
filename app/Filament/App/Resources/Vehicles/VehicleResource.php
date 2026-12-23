<?php

namespace App\Filament\App\Resources\Vehicles;

use App\Enums\VehicleType;
use App\Filament\App\Resources\Vehicles\Pages\CreateVehicle;
use App\Filament\App\Resources\Vehicles\Pages\EditVehicle;
use App\Filament\App\Resources\Vehicles\Pages\ListVehicles;
use App\Filament\Support\TenantResource;
use App\Models\Vehicle;
use App\Models\Warehouse;
use App\Support\Tenancy\CurrentTenant;
use BackedEnum;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Actions\ForceDeleteAction;
use Filament\Actions\RestoreAction;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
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
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rules\Unique;
use UnitEnum;

class VehicleResource extends TenantResource
{
    protected static ?string $model = Vehicle::class;

    protected static string $permission = 'vehicles';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedTruck;

    protected static string|UnitEnum|null $navigationGroup = 'Əməliyyatlar';

    protected static ?int $navigationSort = 40;

    protected static ?string $recordTitleAttribute = 'plate';

    public const FUEL_TYPES = ['diesel' => 'Dizel', 'petrol' => 'Benzin', 'gas' => 'Qaz', 'electric' => 'Elektrik'];

    public static function getModelLabel(): string
    {
        return __('Nəqliyyat vasitəsi');
    }

    public static function getPluralModelLabel(): string
    {
        return __('Nəqliyyat vasitələri');
    }

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()->withoutGlobalScope(SoftDeletingScope::class)->with('warehouse');
    }

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            Section::make(__('Əsas'))->columns(3)->schema([
                TextInput::make('plate')->label(__('Dövlət nömrəsi'))->required()->maxLength(20)
                    ->unique(table: 'vehicles', column: 'plate', ignoreRecord: true,
                        modifyRuleUsing: fn (Unique $rule) => $rule->where('tenant_id', app(CurrentTenant::class)->id())),
                TextInput::make('name')->label(__('Ad / qısa ad'))->maxLength(255),
                Select::make('type')->label(__('Növ'))->options(VehicleType::class)->required()->default(VehicleType::Van),
                TextInput::make('brand')->label(__('Marka'))->maxLength(60),
                TextInput::make('model')->label(__('Model'))->maxLength(60),
                TextInput::make('year')->label(__('Buraxılış ili'))->numeric()->minValue(1980)->maxValue((int) date('Y') + 1),
                Select::make('region_id')->label(__('Region'))->relationship('region', 'name')->preload(),
                Select::make('warehouse_id')->label(__('Baza anbarı'))
                    ->options(fn () => Warehouse::query()->where('is_active', true)->orderBy('name')->pluck('name', 'id'))
                    ->searchable(),
                Toggle::make('is_active')->label(__('Aktiv'))->default(true)->inline(false),
            ])->columnSpanFull(),
            Section::make(__('Tutum'))->columns(4)->schema([
                TextInput::make('capacity_kg')->label(__('Yük tutumu, kq'))->numeric()->minValue(0)->default(0)->required(),
                TextInput::make('capacity_m3')->label(__('Həcm, m³'))->numeric()->minValue(0)->default(0)->required(),
                TextInput::make('capacity_pallets')->label(__('Palet sayı'))->numeric()->integer()->minValue(0),
                Toggle::make('is_refrigerated')->label(__('Soyuducu'))->inline(false)->live(),
                TextInput::make('temp_min_c')->label(__('Ən aşağı temperatur, °C'))->numeric()->minValue(-60)->maxValue(60)
                    ->visible(fn (Get $get) => (bool) $get('is_refrigerated')),
                TextInput::make('temp_max_c')->label(__('Ən yuxarı temperatur, °C'))->numeric()->minValue(-60)->maxValue(60)->gte('temp_min_c')
                    ->visible(fn (Get $get) => (bool) $get('is_refrigerated'))->helperText(__('Həddən kənarda qalsa dispetçerə bildiriş gedir.')),
            ])->columnSpanFull(),
            Section::make(__('Xərc'))->columns(4)->schema([
                Select::make('fuel_type')->label(__('Yanacaq növü'))
                    ->options(collect(self::FUEL_TYPES)->map(fn ($l) => __($l))->all()),
                TextInput::make('fuel_norm_l100')->label(__('Yanacaq norması, l/100 km'))->numeric()->minValue(0),
                TextInput::make('cost_per_km')->label(__('1 km xərci (yanacaqsız)'))->numeric()->minValue(0)
                    ->helperText(__('Təmir, təkər, sığorta, amortizasiya')),
                TextInput::make('odometer_km')->label(__('Speedometr, km'))->numeric()->integer()->minValue(0),
            ])->columnSpanFull(),
            Section::make(__('Sənədlər'))->columns(3)->schema([
                DatePicker::make('insurance_expires_at')->label(__('Sığorta bitir')),
                DatePicker::make('inspection_expires_at')->label(__('Texniki baxış bitir')),
                TextInput::make('gps_tracker_id')->label(__('GPS tracker ID'))->maxLength(60)->helperText(__('IMEI, Wialon ID və ya Traccar identifikatoru')),
            ])->columnSpanFull(),
            Textarea::make('notes')->label(__('Qeyd'))->rows(2)->columnSpanFull(),
        ]);
    }

    /** Red when the document has expired or expires within 30 days. */
    public static function expiryColor(?Carbon $date): ?string
    {
        return $date !== null && $date->lt(today()->addDays(30)) ? 'danger' : null;
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('plate')->label(__('Nömrə'))->searchable()->sortable()
                    ->description(fn (Vehicle $v) => $v->name),
                TextColumn::make('type')->label(__('Növ'))->badge(),
                TextColumn::make('capacity_kg')->label(__('Tutum, kq'))->numeric(0)->sortable()->alignEnd(),
                TextColumn::make('capacity_m3')->label(__('Həcm, m³'))->numeric(2)->alignEnd(),
                TextColumn::make('warehouse.name')->label(__('Anbar'))->toggleable(),
                TextColumn::make('last_seen_at')->label('GPS')->since()->placeholder('—')->toggleable()
                    ->color(fn (Vehicle $v) => $v->isOnline() ? 'success' : 'gray'),
                TextColumn::make('last_temp_c')->label('°C')->placeholder('—')->toggleable()
                    ->color(fn (Vehicle $v) => $v->temperatureOutOfRange() ? 'danger' : null)->tooltip(fn (Vehicle $v) => $v->last_temp_at?->diffForHumans()),
                TextColumn::make('insurance_expires_at')->label(__('Sığorta'))->date('d.m.Y')->sortable()
                    ->color(fn (Vehicle $v) => static::expiryColor($v->insurance_expires_at))->placeholder('—'),
                TextColumn::make('inspection_expires_at')->label(__('Texniki baxış'))->date('d.m.Y')->sortable()
                    ->color(fn (Vehicle $v) => static::expiryColor($v->inspection_expires_at))->placeholder('—'),
                IconColumn::make('is_active')->label(__('Aktiv'))->boolean(),
            ])
            ->filters([
                SelectFilter::make('type')->label(__('Növ'))->options(VehicleType::class),
                SelectFilter::make('warehouse_id')->label(__('Anbar'))
                    ->options(fn () => Warehouse::query()->orderBy('name')->pluck('name', 'id')),
                TernaryFilter::make('is_active')->label(__('Aktiv')),
                TrashedFilter::make(),
            ])
            ->recordActions([
                EditAction::make(),
                DeleteAction::make(),
                RestoreAction::make(),
                ForceDeleteAction::make(),
            ])
            ->defaultSort('plate');
    }

    public static function getPages(): array
    {
        return [
            'index' => ListVehicles::route('/'),
            'create' => CreateVehicle::route('/create'),
            'edit' => EditVehicle::route('/{record}/edit'),
        ];
    }
}
