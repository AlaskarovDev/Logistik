<?php

namespace App\Filament\App\Resources\FuelLogs;

use App\Filament\App\Resources\FuelLogs\Pages\CreateFuelLog;
use App\Filament\App\Resources\FuelLogs\Pages\EditFuelLog;
use App\Filament\App\Resources\FuelLogs\Pages\ListFuelLogs;
use App\Filament\Support\TenantResource;
use App\Models\Driver;
use App\Models\FuelLog;
use App\Models\Vehicle;
use BackedEnum;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\Summarizers\Sum;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use UnitEnum;

class FuelLogResource extends TenantResource
{
    protected static ?string $model = FuelLog::class;

    protected static string $permission = 'fleet';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedBeaker;

    protected static string|UnitEnum|null $navigationGroup = 'Avtopark';

    protected static ?int $navigationSort = 20;

    public static function getModelLabel(): string
    {
        return __('Yanacaq doldurma');
    }

    public static function getPluralModelLabel(): string
    {
        return __('Yanacaq');
    }

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()->with(['vehicle', 'driver']);
    }

    /** @return array<int, string> */
    public static function vehicleOptions(): array
    {
        return Vehicle::query()->orderBy('plate')->get()->mapWithKeys(fn (Vehicle $v) => [$v->id => $v->label()])->all();
    }

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            Section::make()->columns(3)->schema([
                Select::make('vehicle_id')->label(__('Maşın'))->options(fn () => static::vehicleOptions())->searchable()->required(),
                Select::make('driver_id')->label(__('Sürücü'))->options(fn () => Driver::query()->orderBy('name')->pluck('name', 'id'))->searchable(),
                DateTimePicker::make('filled_at')->label(__('Tarix'))->seconds(false)->default(now())->required(),
                TextInput::make('liters')->label(__('Litr'))->numeric()->required()->gt(0),
                TextInput::make('amount')->label(__('Məbləğ'))->numeric()->minValue(0)->default(0),
                TextInput::make('odometer_km')->label(__('Speedometr (km)'))->numeric()->minValue(0),
                Toggle::make('full_tank')->label(__('Tam bak'))->default(true)->inline(false),
                TextInput::make('station')->label(__('Yanacaqdoldurma məntəqəsi'))->maxLength(120),
                Select::make('payment_method')->label(__('Ödəniş'))
                    ->options(['cash' => __('Nağd'), 'card' => __('Kart'), 'fuel_card' => __('Yanacaq kartı')]),
                Textarea::make('note')->label(__('Qeyd'))->rows(2)->columnSpanFull(),
            ])->columnSpanFull(),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('filled_at')->label(__('Tarix'))->dateTime('d.m.Y H:i')->sortable(),
                TextColumn::make('vehicle.plate')->label(__('Maşın'))->searchable(),
                TextColumn::make('driver.name')->label(__('Sürücü'))->placeholder('—'),
                TextColumn::make('liters')->label(__('Litr'))->numeric(2)->alignEnd()->summarize(Sum::make()->label(__('Cəmi'))->numeric(2)),
                TextColumn::make('amount')->label(__('Məbləğ'))->numeric(2)->alignEnd()->summarize(Sum::make()->label(__('Cəmi'))->numeric(2)),
                TextColumn::make('price_per_liter')->label(__('Qiymət/l'))->numeric(3)->alignEnd()->toggleable(),
                TextColumn::make('odometer_km')->label(__('Km'))->numeric()->alignEnd(),
                IconColumn::make('full_tank')->label(__('Tam bak'))->boolean(),
                TextColumn::make('station')->label(__('Məntəqə'))->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                SelectFilter::make('vehicle_id')->label(__('Maşın'))->options(fn () => static::vehicleOptions()),
                Filter::make('period')
                    ->schema([DatePicker::make('from')->label(__('Başlanğıc')), DatePicker::make('until')->label(__('Son'))])
                    ->query(fn (Builder $query, array $data) => $query
                        ->when($data['from'] ?? null, fn ($q, $d) => $q->whereDate('filled_at', '>=', $d))
                        ->when($data['until'] ?? null, fn ($q, $d) => $q->whereDate('filled_at', '<=', $d))),
            ])
            ->recordActions([EditAction::make(), DeleteAction::make()])
            ->defaultSort('filled_at', 'desc');
    }

    public static function getPages(): array
    {
        return [
            'index' => ListFuelLogs::route('/'),
            'create' => CreateFuelLog::route('/create'),
            'edit' => EditFuelLog::route('/{record}/edit'),
        ];
    }
}
