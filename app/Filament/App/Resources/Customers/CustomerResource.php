<?php

namespace App\Filament\App\Resources\Customers;

use App\Filament\App\Resources\Customers\Pages\CreateCustomer;
use App\Filament\App\Resources\Customers\Pages\EditCustomer;
use App\Filament\App\Resources\Customers\Pages\ListCustomers;
use App\Filament\Support\TenantResource;
use App\Models\Customer;
use App\Support\Tenancy\CurrentTenant;
use BackedEnum;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Actions\ForceDeleteAction;
use Filament\Actions\RestoreAction;
use Filament\Forms\Components\CheckboxList;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\TimePicker;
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

class CustomerResource extends TenantResource
{
    protected static ?string $model = Customer::class;

    protected static string $permission = 'customers';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedUserGroup;

    protected static string|UnitEnum|null $navigationGroup = 'Kataloq';

    protected static ?int $navigationSort = 20;

    protected static ?string $recordTitleAttribute = 'name';

    public static function getModelLabel(): string
    {
        return __('Müştəri');
    }

    public static function getPluralModelLabel(): string
    {
        return __('Müştərilər');
    }

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()->withoutGlobalScope(SoftDeletingScope::class);
    }

    /** @return array<int, string> ISO-8601 weekday => short Azerbaijani name */
    public static function weekdays(): array
    {
        return [1 => __('B.e'), 2 => __('Ç.a'), 3 => __('Ç'), 4 => __('C.a'), 5 => __('C'), 6 => __('Ş'), 7 => __('B')];
    }

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            Section::make(__('Əsas'))
                ->columns(2)
                ->schema([
                    TextInput::make('code')->label(__('Kod'))->required()->maxLength(50)
                        ->unique(table: 'customers', column: 'code', ignoreRecord: true,
                            modifyRuleUsing: fn (Unique $rule) => $rule->where('tenant_id', app(CurrentTenant::class)->id())),
                    TextInput::make('name')->label(__('Ad'))->required()->maxLength(255),
                    TextInput::make('legal_name')->label(__('Hüquqi ad'))->maxLength(255),
                    TextInput::make('tax_id')->label(__('VÖEN'))->maxLength(32),
                    TextInput::make('phone')->label(__('Telefon'))->tel()->maxLength(32),
                    TextInput::make('email')->label(__('E-poçt'))->email()->maxLength(255),
                    TextInput::make('contact_person')->label(__('Əlaqə şəxsi'))->maxLength(255),
                ])->columnSpanFull(),

            Section::make(__('Ünvan və koordinat'))
                ->columns(3)
                ->schema([
                    TextInput::make('address')->label(__('Ünvan'))->maxLength(255)->columnSpan(3),
                    TextInput::make('city')->label(__('Şəhər'))->maxLength(100),
                    TextInput::make('district')->label(__('Rayon'))->maxLength(100),
                    Select::make('region_id')->label(__('Region'))->relationship('region', 'name')->searchable()->preload(),
                    TextInput::make('salesman_code')->label(__('Satış nümayəndəsi kodu'))->maxLength(50),
                    Select::make('zone_id')->label(__('Zona'))->relationship('zone', 'name')->searchable()->preload(),
                    TextInput::make('lat')->label(__('Enlik (lat)'))->numeric()->minValue(-90)->maxValue(90),
                    TextInput::make('lng')->label(__('Uzunluq (lng)'))->numeric()->minValue(-180)->maxValue(180),
                    Toggle::make('zone_locked')->label(__('Zonanı kilidlə'))
                        ->helperText(__('Zona koordinatdan avtomatik təyin olunur; kilidləsəniz dəyişməz.')),
                ])->columnSpanFull(),

            Section::make(__('Çatdırılma'))
                ->columns(3)
                ->schema([
                    CheckboxList::make('delivery_days')->label(__('Çatdırılma günləri'))
                        ->options(static::weekdays())->columns(7)->columnSpan(3),
                    TimePicker::make('window_from')->label(__('Qəbul saatı (başlanğıc)'))->seconds(false),
                    TimePicker::make('window_to')->label(__('Qəbul saatı (son)'))->seconds(false)->after('window_from'),
                    TextInput::make('service_minutes')->label(__('Xidmət müddəti (dəq)'))->numeric()->minValue(0)->maxValue(600)->default(10),
                    Select::make('payment_terms')->label(__('Ödəniş şərti'))->options(['cash' => __('Nağd'), 'credit' => __('Nisyə')])->default('cash'),
                    TextInput::make('credit_limit')->label(__('Kredit limiti'))->numeric()->minValue(0),
                    Toggle::make('notify_delivery')->label(__('SMS / WhatsApp bildirişi göndər'))->default(true)->inline(false),
                ])->columnSpanFull(),

            Section::make()
                ->schema([
                    Textarea::make('notes')->label(__('Qeyd'))->maxLength(2000)->rows(3),
                    Toggle::make('is_active')->label(__('Aktiv'))->default(true),
                ])->columnSpanFull(),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('code')->label(__('Kod'))->searchable()->sortable(),
                TextColumn::make('name')->label(__('Ad'))->searchable()->sortable()
                    ->description(fn (Customer $record) => $record->address),
                TextColumn::make('city')->label(__('Şəhər'))->sortable()->toggleable(),
                TextColumn::make('zone.name')->label(__('Zona'))->badge()
                    ->color(fn (Customer $record) => \Filament\Support\Colors\Color::hex($record->zone?->color ?? '#64748b')),
                TextColumn::make('phone')->label(__('Telefon'))->searchable()->toggleable(),
                TextColumn::make('tax_id')->label(__('VÖEN'))->searchable()->toggleable(isToggledHiddenByDefault: true),
                IconColumn::make('has_location')->label(__('Koordinat'))->boolean()
                    ->getStateUsing(fn (Customer $record) => $record->hasLocation()),
                IconColumn::make('is_active')->label(__('Aktiv'))->boolean(),
            ])
            ->filters([
                SelectFilter::make('zone_id')->label(__('Zona'))->relationship('zone', 'name')->preload(),
                TernaryFilter::make('is_active')->label(__('Aktiv')),
                TernaryFilter::make('has_location')->label(__('Koordinat var'))
                    ->queries(
                        true: fn (Builder $query) => $query->whereNotNull('lat')->whereNotNull('lng'),
                        false: fn (Builder $query) => $query->where(fn (Builder $w) => $w->whereNull('lat')->orWhereNull('lng')),
                    ),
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

    public static function getPages(): array
    {
        return [
            'index' => ListCustomers::route('/'),
            'create' => CreateCustomer::route('/create'),
            'edit' => EditCustomer::route('/{record}/edit'),
        ];
    }
}
