<?php

namespace App\Filament\App\Resources\Wms\Waves;

use App\Filament\App\Resources\Wms\Waves\Pages\ListWaves;
use App\Filament\App\Resources\Wms\Waves\Pages\ViewWave;
use App\Filament\Support\TenantResource;
use App\Models\Wms\Wave;
use BackedEnum;
use Filament\Actions\ViewAction;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use UnitEnum;

class WaveResource extends TenantResource
{
    protected static ?string $model = Wave::class;

    protected static string $permission = 'picking';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedRectangleStack;

    protected static string|UnitEnum|null $navigationGroup = 'Anbar (WMS)';

    protected static ?int $navigationSort = 31;

    protected const ABILITY_MAP = ['viewAny' => 'view', 'view' => 'view'];

    public static function getModelLabel(): string
    {
        return __('Yığım dalğası');
    }

    public static function getPluralModelLabel(): string
    {
        return __('Yığım dalğaları');
    }

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()->with(['warehouse', 'creator', 'pickLists.trip.vehicle', 'pickLists' => fn ($q) => $q
            ->withCount(['tasks', 'tasks as open_tasks_count' => fn ($q) => $q->whereIn('status', ['open', 'in_progress'])])]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('number')->label(__('Nömrə'))->searchable()->weight('bold'),
                TextColumn::make('warehouse.name')->label(__('Anbar')),
                TextColumn::make('trips')->label(__('Reyslər'))->badge()->color('gray')
                    ->getStateUsing(fn (Wave $record) => $record->pickLists->map(fn ($l) => trim(($l->trip?->number ?? $l->number).' '.($l->trip?->vehicle?->plate ?? '')))->all()),
                TextColumn::make('progress')->label(__('İcra'))
                    ->getStateUsing(fn (Wave $record) => ($record->pickLists->sum('tasks_count') - $record->pickLists->sum('open_tasks_count')).' / '.$record->pickLists->sum('tasks_count')),
                TextColumn::make('creator.name')->label(__('Yaradan'))->placeholder('—'),
                TextColumn::make('created_at')->label(__('Yaradılıb'))->dateTime('d.m.Y H:i'),
            ])
            ->recordActions([ViewAction::make()])
            ->defaultSort('id', 'desc');
    }

    public static function getPages(): array
    {
        return ['index' => ListWaves::route('/'), 'view' => ViewWave::route('/{record}')];
    }
}
