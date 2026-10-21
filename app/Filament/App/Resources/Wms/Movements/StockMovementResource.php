<?php

namespace App\Filament\App\Resources\Wms\Movements;

use App\Filament\App\Resources\Wms\Movements\Pages\ListStockMovements;
use App\Filament\Support\TenantResource;
use App\Models\Item;
use App\Models\Wms\StockMovement;
use BackedEnum;
use Filament\Forms\Components\DatePicker;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use UnitEnum;

class StockMovementResource extends TenantResource
{
    protected static ?string $model = StockMovement::class;

    protected static string $permission = 'stock';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedArrowsUpDown;

    protected static string|UnitEnum|null $navigationGroup = 'Anbar (WMS)';

    protected static ?int $navigationSort = 60;

    /** The ledger is read-only. */
    protected const ABILITY_MAP = ['viewAny' => 'view', 'view' => 'view'];

    public static function getModelLabel(): string
    {
        return __('Stok hərəkəti');
    }

    public static function getPluralModelLabel(): string
    {
        return __('Stok hərəkətləri');
    }

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()->with(['item', 'lot', 'fromLocation', 'toLocation', 'user', 'reason']);
    }

    /** @return array<string, string> */
    public static function typeOptions(): array
    {
        return array_map(fn ($label) => __($label), StockMovement::TYPES);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('created_at')->label(__('Tarix'))->dateTime('d.m.Y H:i')->sortable(),
                TextColumn::make('type')->label(__('Növ'))->badge()->formatStateUsing(fn (string $state) => static::typeOptions()[$state] ?? $state),
                TextColumn::make('item.name')->label(__('Məhsul'))->searchable()->limit(35)
                    ->description(fn (StockMovement $record) => $record->item?->sku),
                TextColumn::make('lot.lot_no')->label(__('Partiya'))->placeholder('—'),
                TextColumn::make('route')->label(__('Haradan → hara'))
                    ->getStateUsing(fn (StockMovement $record) => ($record->fromLocation?->code ?? '·').' → '.($record->toLocation?->code ?? '·')),
                TextColumn::make('quantity')->label(__('Miqdar'))->numeric(3)->alignEnd(),
                TextColumn::make('user.name')->label(__('İstifadəçi'))->placeholder(__('Sistem')),
                TextColumn::make('reference_type')->label(__('Sənəd'))->toggleable()
                    ->formatStateUsing(fn ($state, StockMovement $record) => $state ? class_basename($state).' #'.$record->reference_id : '—'),
                TextColumn::make('note')->label(__('Qeyd'))->placeholder('—')->toggleable()
                    ->formatStateUsing(fn ($state, StockMovement $record) => trim(($record->reason?->name ?? '').' '.$state)),
            ])
            ->filters([
                SelectFilter::make('type')->label(__('Növ'))->options(static::typeOptions())->multiple(),
                SelectFilter::make('item_id')->label(__('Məhsul'))->searchable()
                    ->getSearchResultsUsing(fn (string $search) => Item::query()
                        ->where(fn ($q) => $q->where('name', 'like', "%{$search}%")->orWhere('sku', 'like', "%{$search}%"))
                        ->limit(50)->pluck('name', 'id')->all())
                    ->getOptionLabelUsing(fn ($value) => Item::find($value)?->name),
                Filter::make('period')
                    ->schema([DatePicker::make('from')->label(__('Başlanğıc')), DatePicker::make('until')->label(__('Son'))])
                    ->query(fn (Builder $query, array $data) => $query
                        ->when($data['from'] ?? null, fn ($q, $d) => $q->whereDate('created_at', '>=', $d))
                        ->when($data['until'] ?? null, fn ($q, $d) => $q->whereDate('created_at', '<=', $d))),
            ])
            ->defaultSort('id', 'desc');
    }

    public static function getPages(): array
    {
        return ['index' => ListStockMovements::route('/')];
    }
}
