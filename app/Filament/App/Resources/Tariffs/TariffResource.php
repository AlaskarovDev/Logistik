<?php

namespace App\Filament\App\Resources\Tariffs;

use App\Filament\App\Resources\Tariffs\Pages\CreateTariff;
use App\Filament\App\Resources\Tariffs\Pages\EditTariff;
use App\Filament\App\Resources\Tariffs\Pages\ListTariffs;
use App\Filament\Support\TenantResource;
use App\Models\Customer;
use App\Models\Region;
use App\Models\Tariff;
use App\Models\Zone;
use BackedEnum;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use UnitEnum;

class TariffResource extends TenantResource
{
    protected static ?string $model = Tariff::class;

    protected static string $permission = 'costs';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedCurrencyDollar;

    protected static string|UnitEnum|null $navigationGroup = 'Əməliyyatlar';

    protected static ?int $navigationSort = 75;

    protected const ABILITY_MAP = [
        'viewAny' => 'view', 'view' => 'view',
        'create' => 'manage', 'update' => 'manage', 'delete' => 'manage', 'deleteAny' => 'manage',
    ];

    public static function getModelLabel(): string
    {
        return __('Tarif');
    }

    public static function getPluralModelLabel(): string
    {
        return __('Tariflər');
    }

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()->with(['customer', 'zone', 'region']);
    }

    public static function form(Schema $schema): Schema
    {
        $money = fn (string $name, string $label) => TextInput::make($name)->label($label)->numeric()->minValue(0)->maxValue(99999999);

        return $schema->components([
            Section::make(__('Kimə aiddir'))->columns(3)
                ->description(__('Hamısı boşdursa ümumi tarifdir. Ən dəqiq uyğun gələn tarif işləyir: müştəri, sonra zona, sonra region.'))
                ->schema([
                    TextInput::make('name')->label(__('Ad'))->required()->maxLength(120)->columnSpan(2),
                    Toggle::make('is_active')->label(__('Aktiv'))->default(true)->inline(false),
                    Select::make('customer_id')->label(__('Müştəri'))->searchable()
                        ->getSearchResultsUsing(fn (string $search) => Customer::query()
                            ->where(fn ($q) => $q->where('name', 'like', "%{$search}%")->orWhere('code', 'like', "%{$search}%"))
                            ->limit(50)->get()->mapWithKeys(fn ($c) => [$c->id => "{$c->code} — {$c->name}"]))
                        ->getOptionLabelUsing(fn ($value) => ($c = Customer::find($value)) ? "{$c->code} — {$c->name}" : null),
                    Select::make('zone_id')->label(__('Zona'))->options(fn () => Zone::query()->orderBy('name')->pluck('name', 'id'))->searchable(),
                    Select::make('region_id')->label(__('Region'))->options(fn () => Region::query()->active()->pluck('name', 'id'))->searchable(),
                    DatePicker::make('valid_from')->label(__('Qüvvədədir (dan)')),
                    DatePicker::make('valid_until')->label(__('Qüvvədədir (dək)'))->afterOrEqual('valid_from'),
                ])->columnSpanFull(),
            Section::make(__('Qiymət'))->columns(4)->schema([
                $money('base_fee', __('Sabit haqq'))->default(0)->required(),
                $money('per_kg', __('1 kq üçün'))->default(0)->required(),
                $money('per_m3', __('1 m³ üçün'))->default(0)->required(),
                $money('per_pallet', __('1 palet üçün'))->default(0)->required(),
                TextInput::make('cold_surcharge_pct')->label(__('Soyuducu əlavəsi (%)'))->numeric()->minValue(0)->maxValue(500)->default(0)->required(),
                $money('min_fee', __('Minimum haqq')),
                $money('free_from_amount', __('Bu məbləğdən yuxarı pulsuz'))->helperText(__('Sifarişdəki malın məbləği')),
            ])->columnSpanFull(),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('name')->label(__('Ad'))->searchable()->sortable(),
                TextColumn::make('scope')->label(__('Kimə aiddir'))->badge()->color('gray')
                    ->getStateUsing(fn (Tariff $t) => array_values(array_filter([$t->customer?->name, $t->zone?->name, $t->region?->name])) ?: [__('Hamı')]),
                TextColumn::make('base_fee')->label(__('Sabit'))->numeric(2)->alignEnd(),
                TextColumn::make('per_kg')->label(__('kq'))->numeric(4)->alignEnd(),
                TextColumn::make('per_pallet')->label(__('palet'))->numeric(2)->alignEnd()->toggleable(),
                TextColumn::make('min_fee')->label(__('Minimum'))->numeric(2)->alignEnd()->placeholder('—'),
                TextColumn::make('valid_until')->label(__('Bitir'))->date('d.m.Y')->placeholder('—'),
                IconColumn::make('is_active')->label(__('Aktiv'))->boolean(),
            ])
            ->recordActions([EditAction::make(), DeleteAction::make()])
            ->defaultSort('name');
    }

    public static function getPages(): array
    {
        return [
            'index' => ListTariffs::route('/'),
            'create' => CreateTariff::route('/create'),
            'edit' => EditTariff::route('/{record}/edit'),
        ];
    }
}
