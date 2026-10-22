<?php

namespace App\Filament\App\Resources\Zones;

use App\Filament\App\Resources\Zones\Pages\CreateZone;
use App\Filament\App\Resources\Zones\Pages\EditZone;
use App\Filament\App\Resources\Zones\Pages\ListZones;
use App\Filament\Support\TenantResource;
use App\Enums\OrderStatus;
use App\Models\Customer;
use App\Models\Order;
use App\Models\Warehouse;
use App\Models\Zone;
use App\Support\Tenancy\CurrentTenant;
use BackedEnum;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\CheckboxList;
use Filament\Forms\Components\ColorPicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Forms\Components\ViewField;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\ColorColumn;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\Rules\Unique;
use UnitEnum;

class ZoneResource extends TenantResource
{
    protected static ?string $model = Zone::class;

    protected static string $permission = 'zones';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedGlobeEuropeAfrica;

    protected static string|UnitEnum|null $navigationGroup = 'Əməliyyatlar';

    protected static ?int $navigationSort = 50;

    public const DAYS = [1 => 'B.e.', 2 => 'Ç.a.', 3 => 'Ç.', 4 => 'C.a.', 5 => 'C.', 6 => 'Ş.', 7 => 'B.'];

    public static function getModelLabel(): string
    {
        return __('Zona');
    }

    public static function getPluralModelLabel(): string
    {
        return __('Çatdırılma zonaları');
    }

    public static function form(Schema $schema): Schema
    {
        return $schema->columns(3)->components([
            Section::make()->columnSpan(1)->schema([
                TextInput::make('code')->label(__('Kod'))->required()->maxLength(50)
                    ->unique(table: 'zones', column: 'code', ignoreRecord: true,
                        modifyRuleUsing: fn (Unique $rule) => $rule->where('tenant_id', app(CurrentTenant::class)->id())),
                TextInput::make('name')->label(__('Ad'))->required()->maxLength(120),
                ColorPicker::make('color')->label(__('Rəng'))->default('#0ea5e9'),
                Select::make('warehouse_id')->label(__('Anbar'))->options(fn () => Warehouse::query()->pluck('name', 'id')),
                CheckboxList::make('delivery_days')->label(__('Çatdırılma günləri'))->options(self::DAYS)->columns(4),
                TextInput::make('priority')->label(__('Prioritet (üst-üstə düşəndə)'))->numeric()->default(0),
                Select::make('drivers')->label(__('Sürücülər'))->multiple()->relationship('drivers', 'name')->preload()
                    ->helperText(__('Zonalar üzrə avtomatik planlamada bu zonanın sifarişləri təyin olunmuş maşın və sürücülərə verilir.')),
                Select::make('vehicles')->label(__('Maşınlar'))->multiple()->relationship('vehicles', 'plate')->preload(),
                Toggle::make('is_active')->label(__('Aktiv'))->default(true),
            ]),
            Section::make(__('Zona sərhədi'))
                ->description(__('Sol paneldəki alətlərlə poliqon çəkin, redaktə edin və ya kəsin.'))
                ->columnSpan(2)
                ->schema([
                    ViewField::make('polygon')->hiddenLabel()->view('filament.forms.zone-map')
                        ->viewData(fn (?Model $record) => [
                            'others' => Zone::query()->when($record, fn ($q) => $q->whereKeyNot($record->id))
                                ->get(['name', 'color', 'polygon'])->map(fn ($z) => ['name' => $z->name, 'color' => $z->color, 'polygon' => $z->polygon])->all(),
                            'customers' => Customer::query()->whereNotNull('lat')->limit(5000)->get(['lat', 'lng'])
                                ->map(fn ($c) => [$c->lat, $c->lng])->all(),
                        ]),
                ]),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                ColorColumn::make('color')->label(''),
                TextColumn::make('code')->label(__('Kod'))->searchable(),
                TextColumn::make('name')->label(__('Ad'))->searchable(),
                TextColumn::make('warehouse.name')->label(__('Anbar'))->placeholder('—'),
                TextColumn::make('delivery_days')->label(__('Günlər'))->badge()
                    ->formatStateUsing(fn ($state) => self::DAYS[$state] ?? $state),
                TextColumn::make('city_name')->label(__('Şəhər'))->placeholder('—')->toggleable(),
                TextColumn::make('customers_count')->label(__('Müştəri'))->counts('customers'),
                TextColumn::make('drivers.name')->label(__('Sürücülər'))->badge()->color('success')->placeholder('—')->toggleable(),
                TextColumn::make('vehicles.plate')->label(__('Maşınlar'))->badge()->color('info')->placeholder('—')->toggleable(),
                IconColumn::make('polygon')->label(__('Sərhəd'))->boolean()->getStateUsing(fn (Zone $z) => ! empty($z->polygon)),
                IconColumn::make('is_active')->label(__('Aktiv'))->boolean(),
            ])
            ->recordActions([EditAction::make(), DeleteAction::make()])
            ->defaultSort('priority', 'desc');
    }

    /** Re-run point-in-polygon for every customer that is not pinned. */
    public static function reassignCustomers(): int
    {
        $zones = Zone::query()->where('is_active', true)->whereNotNull('polygon')->orderByDesc('priority')->orderBy('id')->get();
        $changed = 0;

        Customer::query()->where('zone_locked', false)->whereNotNull('lat')->chunkById(500, function ($customers) use ($zones, &$changed) {
            foreach ($customers as $customer) {
                $zoneId = $zones->first(fn (Zone $z) => $z->contains($customer->lat, $customer->lng))?->id;
                if ($customer->zone_id !== $zoneId) {
                    $customer->zone_id = $zoneId;
                    $customer->saveQuietly();
                    $changed++;
                }
            }
        });

        // Pool orders follow their customer's zone (orders with own coordinates keep theirs).
        Order::query()->whereIn('status', [OrderStatus::New->value, OrderStatus::Failed->value])->whereNull('lat')
            ->with('customer:id,zone_id')->chunkById(500, function ($orders) {
                foreach ($orders as $order) {
                    if ($order->zone_id !== $order->customer?->zone_id) {
                        $order->forceFill(['zone_id' => $order->customer?->zone_id])->saveQuietly();
                    }
                }
            });

        return $changed;
    }

    public static function getPages(): array
    {
        return [
            'index' => ListZones::route('/'),
            'create' => CreateZone::route('/create'),
            'edit' => EditZone::route('/{record}/edit'),
        ];
    }
}
