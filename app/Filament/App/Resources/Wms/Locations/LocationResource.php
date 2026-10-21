<?php

namespace App\Filament\App\Resources\Wms\Locations;

use App\Filament\App\Resources\Wms\Locations\Pages\CreateLocation;
use App\Filament\App\Resources\Wms\Locations\Pages\EditLocation;
use App\Filament\App\Resources\Wms\Locations\Pages\ListLocations;
use App\Filament\App\Resources\Wms\Locations\RelationManagers\PickFacesRelationManager;
use App\Filament\Support\TenantResource;
use App\Models\Warehouse;
use App\Models\Wms\Location;
use BackedEnum;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\Select;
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
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Validation\Rules\Unique;
use UnitEnum;

class LocationResource extends TenantResource
{
    protected static ?string $model = Location::class;

    protected static string $permission = 'locations';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedSquares2x2;

    protected static string|UnitEnum|null $navigationGroup = 'Anbar (WMS)';

    protected static ?int $navigationSort = 50;

    protected static ?string $recordTitleAttribute = 'code';

    public static function getModelLabel(): string
    {
        return __('Anbar yeri');
    }

    public static function getPluralModelLabel(): string
    {
        return __('Anbar yerləri (bin)');
    }

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()->with('warehouse')->withSum('stock as on_hand', 'quantity');
    }

    /** @return array<string, string> */
    public static function typeOptions(): array
    {
        return array_map(fn ($label) => __($label), Location::TYPES);
    }

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            Section::make()->columns(3)->schema([
                Select::make('warehouse_id')->label(__('Anbar'))->required()
                    ->options(fn () => Warehouse::query()->orderBy('name')->pluck('name', 'id')),
                TextInput::make('code')->label(__('Kod'))->required()->maxLength(40)
                    ->unique(table: 'locations', column: 'code', ignoreRecord: true,
                        modifyRuleUsing: fn (Unique $rule, Get $get) => $rule->where('warehouse_id', $get('warehouse_id'))),
                TextInput::make('barcode')->label(__('Barkod'))->maxLength(64)->helperText(__('Boş qalsa kod istifadə olunur.')),
                Select::make('type')->label(__('Növ'))->options(static::typeOptions())->required()->default('storage'),
                TextInput::make('zone')->label(__('Zona'))->maxLength(20),
                TextInput::make('aisle')->label(__('Sıra (aisle)'))->maxLength(10),
                TextInput::make('rack')->label(__('Rəf'))->maxLength(10),
                TextInput::make('level')->label(__('Mərtəbə'))->maxLength(10),
                TextInput::make('bin')->label(__('Göz (bin)'))->maxLength(10),
                TextInput::make('walk_sequence')->label(__('Yol ardıcıllığı'))->numeric()->default(0)->minValue(0),
                TextInput::make('max_weight_kg')->label(__('Maks. çəki (kq)'))->numeric()->minValue(0),
                Toggle::make('is_pickable')->label(__('Yığım üçün yararlı'))->default(true)->inline(false),
                Toggle::make('is_active')->label(__('Aktiv'))->default(true)->inline(false),
            ])->columnSpanFull(),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('code')->label(__('Kod'))->searchable()->sortable()->weight('bold'),
                TextColumn::make('type')->label(__('Növ'))->badge()->formatStateUsing(fn (string $state) => static::typeOptions()[$state] ?? $state),
                TextColumn::make('warehouse.name')->label(__('Anbar')),
                TextColumn::make('walk_sequence')->label(__('Yol ardıcıllığı'))->sortable(),
                TextColumn::make('on_hand')->label(__('Stok'))->numeric(3)->placeholder('0'),
                IconColumn::make('is_pickable')->label(__('Yığım'))->boolean()->toggleable(),
                IconColumn::make('is_active')->label(__('Aktiv'))->boolean(),
            ])
            ->filters([
                SelectFilter::make('warehouse_id')->label(__('Anbar'))->options(fn () => Warehouse::query()->orderBy('name')->pluck('name', 'id')),
                SelectFilter::make('type')->label(__('Növ'))->options(static::typeOptions()),
                TernaryFilter::make('is_active')->label(__('Aktiv')),
            ])
            ->recordActions([EditAction::make(), DeleteAction::make()])
            ->defaultSort('walk_sequence');
    }

    /**
     * Generate a block of bins. Aisles are walked in an S-shape: odd aisles
     * front-to-back, even aisles back-to-front.
     *
     * @return array{created: int, skipped: int}
     */
    public static function generate(int $warehouseId, string $prefix, string $aisles, int $racks, int $levels, string $type, int $start): array
    {
        $aisleList = static::parseRange($aisles);
        $existing = Location::query()->where('warehouse_id', $warehouseId)->pluck('code')->flip();
        $seq = $start;
        $created = 0;
        $skipped = 0;

        foreach ($aisleList as $i => $aisle) {
            $rackOrder = range(1, max(1, $racks));
            if ($i % 2 === 1) {
                $rackOrder = array_reverse($rackOrder);
            }
            foreach ($rackOrder as $rack) {
                foreach (range(1, max(1, $levels)) as $level) {
                    $code = $prefix.$aisle.'-'.str_pad((string) $rack, 2, '0', STR_PAD_LEFT).'-'.$level;
                    $seq++;
                    if (isset($existing[$code])) {
                        $skipped++;
                        continue;
                    }
                    Location::query()->create([
                        'warehouse_id' => $warehouseId,
                        'code' => $code,
                        'type' => $type,
                        'zone' => $prefix !== '' ? rtrim($prefix, '-') : null,
                        'aisle' => (string) $aisle,
                        'rack' => str_pad((string) $rack, 2, '0', STR_PAD_LEFT),
                        'level' => (string) $level,
                        'walk_sequence' => $seq,
                        'is_pickable' => in_array($type, ['pick', 'storage'], true),
                    ]);
                    $created++;
                }
            }
        }

        return ['created' => $created, 'skipped' => $skipped];
    }

    /** "A-C" → [A,B,C]; "1-3" → [1,2,3]; "A,C,F" → [A,C,F]. */
    public static function parseRange(string $input): array
    {
        $input = strtoupper(trim($input));
        if (preg_match('/^([A-Z])\s*-\s*([A-Z])$/', $input, $m)) {
            return range($m[1], $m[2]);
        }
        if (preg_match('/^(\d+)\s*-\s*(\d+)$/', $input, $m)) {
            return array_map(fn ($n) => str_pad((string) $n, strlen($m[1]), '0', STR_PAD_LEFT), range((int) $m[1], (int) $m[2]));
        }

        return array_values(array_filter(array_map('trim', explode(',', $input)), fn ($v) => $v !== ''));
    }

    public static function getRelations(): array
    {
        return [PickFacesRelationManager::class];
    }

    public static function getPages(): array
    {
        return [
            'index' => ListLocations::route('/'),
            'create' => CreateLocation::route('/create'),
            'edit' => EditLocation::route('/{record}/edit'),
        ];
    }
}
