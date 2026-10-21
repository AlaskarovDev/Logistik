<?php

namespace App\Filament\App\Resources\Wms\PickLists;

use App\Filament\App\Resources\Wms\PickLists\Pages\ListPickLists;
use App\Filament\App\Resources\Wms\PickLists\Pages\ViewPickList;
use App\Filament\Support\TenantResource;
use App\Models\Wms\PickList;
use BackedEnum;
use Filament\Actions\ViewAction;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use UnitEnum;

class PickListResource extends TenantResource
{
    protected static ?string $model = PickList::class;

    protected static string $permission = 'picking';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedQueueList;

    protected static string|UnitEnum|null $navigationGroup = 'Anbar (WMS)';

    protected static ?int $navigationSort = 30;

    protected static ?string $recordTitleAttribute = 'number';

    protected const ABILITY_MAP = ['viewAny' => 'view', 'view' => 'view'];

    public static function getModelLabel(): string
    {
        return __('Yığım vərəqi');
    }

    public static function getPluralModelLabel(): string
    {
        return __('Yığım vərəqləri');
    }

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()->with(['trip.driver', 'trip.vehicle', 'warehouse', 'assignee'])
            ->withCount(['tasks', 'tasks as open_tasks_count' => fn ($q) => $q->whereIn('status', ['open', 'in_progress'])]);
    }

    /** @return array<string, string> */
    public static function statusOptions(): array
    {
        return array_map(fn ($label) => __($label), PickList::STATUSES);
    }

    public static function statusColor(string $status): string
    {
        return match ($status) {
            'open' => 'gray', 'in_progress' => 'warning', 'picked' => 'info', 'loaded' => 'success', default => 'danger',
        };
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('number')->label(__('Nömrə'))->searchable()->weight('bold'),
                TextColumn::make('trip.planned_date')->label(__('Tarix'))->date('d.m.Y'),
                TextColumn::make('trip.driver.name')->label(__('Sürücü'))->placeholder('—'),
                TextColumn::make('trip.vehicle.plate')->label(__('Maşın'))->placeholder('—'),
                TextColumn::make('status')->label(__('Status'))->badge()
                    ->color(fn (string $state) => static::statusColor($state))
                    ->formatStateUsing(fn (string $state) => static::statusOptions()[$state] ?? $state),
                TextColumn::make('progress')->label(__('İcra'))
                    ->getStateUsing(fn (PickList $record) => ($record->tasks_count - $record->open_tasks_count).' / '.$record->tasks_count),
                TextColumn::make('assignee.name')->label(__('Anbardar'))->placeholder('—'),
                TextColumn::make('created_at')->label(__('Yaradılıb'))->dateTime('d.m.Y H:i')->toggleable(),
            ])
            ->filters([
                SelectFilter::make('status')->label(__('Status'))->options(static::statusOptions())->multiple(),
            ])
            ->recordActions([ViewAction::make()])
            ->defaultSort('id', 'desc');
    }

    public static function getPages(): array
    {
        return [
            'index' => ListPickLists::route('/'),
            'view' => ViewPickList::route('/{record}'),
        ];
    }
}
