<?php

namespace App\Filament\App\Resources\Wms\Tasks;

use App\Filament\App\Resources\Wms\Tasks\Pages\ListWarehouseTasks;
use App\Filament\Support\TenantResource;
use App\Models\Wms\Location;
use App\Models\Wms\WarehouseTask;
use App\Services\Wms\PickingService;
use App\Services\Wms\ReceivingService;
use App\Services\Wms\StockException;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Gate;
use UnitEnum;

class WarehouseTaskResource extends TenantResource
{
    protected static ?string $model = WarehouseTask::class;

    protected static string $permission = 'picking';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedClipboardDocumentCheck;

    protected static string|UnitEnum|null $navigationGroup = 'Anbar (WMS)';

    protected static ?int $navigationSort = 40;

    protected const ABILITY_MAP = ['viewAny' => 'view', 'view' => 'view'];

    public static function getModelLabel(): string
    {
        return __('Anbar tapşırığı');
    }

    public static function getPluralModelLabel(): string
    {
        return __('Anbar tapşırıqları');
    }

    public static function getNavigationBadge(): ?string
    {
        $open = WarehouseTask::query()->whereIn('status', ['open', 'in_progress'])->count();

        return $open > 0 ? (string) $open : null;
    }

    /** @return array<string, string> */
    public static function typeOptions(): array
    {
        return array_map(fn ($label) => __($label), WarehouseTask::TYPES);
    }

    /** @return array<string, string> */
    public static function statusOptions(): array
    {
        return array_map(fn ($label) => __($label), WarehouseTask::STATUSES);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query) => $query->with(['item', 'lot', 'fromLocation', 'toLocation', 'assignee', 'pickList']))
            ->columns([
                TextColumn::make('type')->label(__('Növ'))->badge()->formatStateUsing(fn (string $state) => static::typeOptions()[$state] ?? $state),
                TextColumn::make('status')->label(__('Status'))->badge()
                    ->color(fn (string $state) => match ($state) { 'done' => 'success', 'short' => 'danger', 'cancelled' => 'gray', 'in_progress' => 'warning', default => 'info' })
                    ->formatStateUsing(fn (string $state) => static::statusOptions()[$state] ?? $state),
                TextColumn::make('item.name')->label(__('Məhsul'))->searchable()->limit(35)
                    ->description(fn (WarehouseTask $record) => $record->item?->sku),
                TextColumn::make('lot.lot_no')->label(__('Partiya'))->placeholder('—'),
                TextColumn::make('fromLocation.code')->label(__('Haradan'))->placeholder('—'),
                TextColumn::make('toLocation.code')->label(__('Hara'))->placeholder('—'),
                TextColumn::make('quantity')->label(__('Miqdar'))->numeric(3)->alignEnd(),
                TextColumn::make('done_qty')->label(__('İcra'))->numeric(3)->alignEnd(),
                TextColumn::make('pickList.number')->label(__('Yığım vərəqi'))->placeholder('—')->toggleable(),
                TextColumn::make('assignee.name')->label(__('İcraçı'))->placeholder('—')->toggleable(),
                TextColumn::make('created_at')->label(__('Yaradılıb'))->since()->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                SelectFilter::make('type')->label(__('Növ'))->options(static::typeOptions()),
                SelectFilter::make('status')->label(__('Status'))->options(static::statusOptions())->multiple(),
            ])
            ->recordActions([
                Action::make('confirmMove')->label(__('Təsdiq et'))->icon(Heroicon::OutlinedCheck)->color('success')
                    ->visible(fn (WarehouseTask $record) => $record->isOpen() && $record->type !== 'pick' && Gate::any(['picking.execute', 'receipts.receive']))
                    ->schema([
                        Select::make('to_location_id')->label(__('Hədəf yer'))->searchable()->required()
                            ->default(fn (WarehouseTask $record) => $record->to_location_id)
                            ->options(fn (WarehouseTask $record) => Location::query()->where('warehouse_id', $record->warehouse_id)
                                ->where('is_active', true)->orderBy('code')->pluck('code', 'id')),
                        TextInput::make('qty')->label(__('Miqdar'))->numeric()->required()->gt(0)
                            ->default(fn (WarehouseTask $record) => round($record->quantity - $record->done_qty, 3)),
                    ])
                    ->action(fn (WarehouseTask $record, array $data) => static::attempt(fn () => app(ReceivingService::class)->confirmMoveTask(
                        $record, Location::query()->findOrFail($data['to_location_id']), (float) $data['qty'], auth()->id(),
                    ))),
                Action::make('confirmPick')->label(__('Yığıldı'))->icon(Heroicon::OutlinedCheck)->color('success')
                    ->visible(fn (WarehouseTask $record) => $record->isOpen() && $record->type === 'pick' && $record->from_location_id && Gate::allows('picking.execute'))
                    ->schema([
                        TextInput::make('qty')->label(__('Yığılan miqdar'))->numeric()->required()->minValue(0)
                            ->default(fn (WarehouseTask $record) => round($record->quantity - $record->done_qty, 3)),
                    ])
                    ->action(fn (WarehouseTask $record, array $data) => static::attempt(fn () => app(PickingService::class)->confirmPick($record, (float) $data['qty'], auth()->id()))),
            ])
            ->defaultSort('id', 'desc');
    }

    public static function attempt(callable $callback): void
    {
        try {
            $callback();
            Notification::make()->success()->title(__('Tapşırıq təsdiqləndi'))->send();
        } catch (StockException $e) {
            Notification::make()->danger()->title($e->getMessage())->send();
        }
    }

    public static function getPages(): array
    {
        return ['index' => ListWarehouseTasks::route('/')];
    }
}
