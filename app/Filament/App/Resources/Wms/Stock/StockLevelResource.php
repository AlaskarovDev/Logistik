<?php

namespace App\Filament\App\Resources\Wms\Stock;

use App\Enums\ReasonKind;
use App\Filament\App\Resources\Wms\Locations\LocationResource;
use App\Filament\App\Resources\Wms\Stock\Pages\ListStockLevels;
use App\Filament\Support\TenantResource;
use App\Models\Reason;
use App\Models\Warehouse;
use App\Models\Wms\Location;
use App\Models\Wms\StockLevel;
use App\Services\Wms\StockException;
use App\Services\Wms\StockService;
use BackedEnum;
use Closure;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\Summarizers\Sum;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use UnitEnum;

class StockLevelResource extends TenantResource
{
    protected static ?string $model = StockLevel::class;

    protected static string $permission = 'stock';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedArchiveBox;

    protected static string|UnitEnum|null $navigationGroup = 'Anbar (WMS)';

    protected static ?int $navigationSort = 10;

    protected const ABILITY_MAP = ['viewAny' => 'view', 'view' => 'view'];

    public static function getModelLabel(): string
    {
        return __('Stok qalığı');
    }

    public static function getPluralModelLabel(): string
    {
        return __('Stok qalıqları');
    }

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()->with(['item', 'lot', 'location', 'warehouse'])->where('quantity', '>', 0);
    }

    /** @return array<string, string> */
    public static function statusOptions(): array
    {
        return array_map(fn ($label) => __($label), StockLevel::STATUSES);
    }

    /** Runs a stock operation and turns StockException into a notification. */
    public static function attempt(Closure $callback, string $success): void
    {
        try {
            $callback(app(StockService::class));
            Notification::make()->success()->title($success)->send();
        } catch (StockException $e) {
            Notification::make()->danger()->title($e->getMessage())->send();
        }
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('item.sku')->label('SKU')->searchable(),
                TextColumn::make('item.name')->label(__('Məhsul'))->searchable()->limit(40),
                TextColumn::make('location.code')->label(__('Yer'))->searchable()->sortable(),
                TextColumn::make('warehouse.name')->label(__('Anbar'))->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('lot.lot_no')->label(__('Partiya'))->placeholder('—')
                    ->description(fn (StockLevel $record) => $record->lot?->expiry_date?->format('d.m.Y'))
                    ->color(fn (StockLevel $record) => match (true) {
                        $record->lot?->expiry_date === null => null,
                        $record->lot->expiry_date->lt(today()) => 'danger',
                        $record->lot->expiry_date->lte(today()->addDays(30)) => 'warning',
                        default => null,
                    }),
                TextColumn::make('status')->label(__('Status'))->badge()
                    ->color(fn (string $state) => $state === 'available' ? 'success' : ($state === 'qc' ? 'warning' : 'danger'))
                    ->formatStateUsing(fn (string $state) => static::statusOptions()[$state] ?? $state),
                TextColumn::make('quantity')->label(__('Miqdar'))->numeric(3)->alignEnd()->sortable()
                    ->summarize(Sum::make()->label(__('Cəmi'))->numeric(3)),
                TextColumn::make('reserved_qty')->label(__('Rezerv'))->numeric(3)->alignEnd(),
                TextColumn::make('free')->label(__('Sərbəst'))->alignEnd()
                    ->getStateUsing(fn (StockLevel $record) => number_format($record->freeQty(), 3, '.', ' ')),
                TextColumn::make('item.unit')->label(__('Vahid'))->toggleable(),
            ])
            ->filters([
                SelectFilter::make('warehouse_id')->label(__('Anbar'))->options(fn () => Warehouse::query()->orderBy('name')->pluck('name', 'id')),
                SelectFilter::make('status')->label(__('Status'))->options(static::statusOptions()),
                Filter::make('location_type')
                    ->schema([Select::make('type')->label(__('Yer növü'))->options(LocationResource::typeOptions())])
                    ->query(fn (Builder $query, array $data) => $query->when($data['type'] ?? null,
                        fn ($q, $type) => $q->whereHas('location', fn ($l) => $l->where('type', $type)))),
                Filter::make('expiring')
                    ->schema([TextInput::make('days')->label(__('N gün ərzində bitən partiyalar'))->numeric()->minValue(0)])
                    ->query(fn (Builder $query, array $data) => $query->when(filled($data['days'] ?? null),
                        fn ($q) => $q->whereHas('lot', fn ($l) => $l->whereNotNull('expiry_date')
                            ->whereDate('expiry_date', '<=', today()->addDays((int) $data['days'])->toDateString())))),
            ])
            ->recordActions([
                ActionGroup::make([
                    Action::make('adjust')->label(__('Düzəliş'))->icon(Heroicon::OutlinedAdjustmentsHorizontal)
                        ->visible(fn () => static::canPermission('adjust'))
                        ->schema([
                            TextInput::make('quantity')->label(__('Yeni miqdar'))->numeric()->required()->minValue(0)
                                ->default(fn (StockLevel $record) => $record->quantity),
                            Select::make('reason_id')->label(__('Səbəb'))->required()
                                ->options(fn () => Reason::query()->ofKind(ReasonKind::StockAdjustment)->pluck('name', 'id')),
                        ])
                        ->action(fn (StockLevel $record, array $data) => static::attempt(
                            fn (StockService $stock) => $stock->setQuantity($record->item, $record->location, $record->lot, (float) $data['quantity'], 'adjust', null, [
                                'status' => $record->status, 'reason_id' => $data['reason_id'],
                            ]),
                            __('Stok düzəldildi'),
                        )),
                    Action::make('transfer')->label(__('Köçür'))->icon(Heroicon::OutlinedArrowsRightLeft)
                        ->visible(fn () => static::canPermission('transfer'))
                        ->schema([
                            Select::make('to_location_id')->label(__('Hədəf yer'))->required()->searchable()
                                ->options(fn (StockLevel $record) => Location::query()->where('warehouse_id', $record->warehouse_id)
                                    ->where('is_active', true)->whereKeyNot($record->location_id)->orderBy('code')->pluck('code', 'id')),
                            TextInput::make('quantity')->label(__('Miqdar'))->numeric()->required()->gt(0)
                                ->default(fn (StockLevel $record) => $record->freeQty()),
                        ])
                        ->action(fn (StockLevel $record, array $data) => static::attempt(
                            fn (StockService $stock) => $stock->move($record->item, $record->location, Location::query()->findOrFail($data['to_location_id']),
                                (float) $data['quantity'], $record->lot, 'transfer', null, ['from_status' => $record->status]),
                            __('Köçürüldü'),
                        )),
                    Action::make('status')->label(__('Status dəyiş'))->icon(Heroicon::OutlinedTag)
                        ->visible(fn () => static::canPermission('adjust'))
                        ->schema([
                            Select::make('to_status')->label(__('Yeni status'))->required()
                                ->options(fn (StockLevel $record) => collect(static::statusOptions())->except($record->status)->all()),
                            TextInput::make('quantity')->label(__('Miqdar'))->numeric()->required()->gt(0)
                                ->default(fn (StockLevel $record) => $record->freeQty()),
                        ])
                        ->action(fn (StockLevel $record, array $data) => static::attempt(
                            fn (StockService $stock) => $stock->changeStatus($record->item, $record->location, $record->lot, (float) $data['quantity'], $record->status, $data['to_status']),
                            __('Status dəyişdirildi'),
                        )),
                ]),
            ])
            ->defaultSort('id', 'desc');
    }

    public static function getPages(): array
    {
        return ['index' => ListStockLevels::route('/')];
    }
}
