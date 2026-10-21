<?php

namespace App\Filament\App\Resources\Wms\Counts;

use App\Filament\App\Resources\Wms\Counts\Pages\CreateCountSession;
use App\Filament\App\Resources\Wms\Counts\Pages\ListCountSessions;
use App\Filament\App\Resources\Wms\Counts\Pages\ViewCountSession;
use App\Filament\App\Resources\Wms\Counts\RelationManagers\LinesRelationManager;
use App\Filament\Support\TenantResource;
use App\Models\Warehouse;
use App\Models\Wms\CountSession;
use App\Models\Wms\Location;
use BackedEnum;
use Filament\Actions\ViewAction;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use UnitEnum;

class CountSessionResource extends TenantResource
{
    protected static ?string $model = CountSession::class;

    protected static string $permission = 'counts';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedCalculator;

    protected static string|UnitEnum|null $navigationGroup = 'Anbar (WMS)';

    protected static ?int $navigationSort = 45;

    protected static ?string $recordTitleAttribute = 'number';

    protected const ABILITY_MAP = ['viewAny' => 'view', 'view' => 'view', 'create' => 'manage'];

    public static function getModelLabel(): string
    {
        return __('Sayım');
    }

    public static function getPluralModelLabel(): string
    {
        return __('İnventarizasiya');
    }

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()->with('warehouse')->withCount(['lines', 'lines as counted_count' => fn ($q) => $q->whereNotNull('counted_qty')]);
    }

    /** @return array<string, string> */
    public static function statusOptions(): array
    {
        return array_map(fn ($label) => __($label), CountSession::STATUSES);
    }

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            Section::make()->columns(2)->schema([
                Select::make('warehouse_id')->label(__('Anbar'))->required()->live()
                    ->options(fn () => Warehouse::query()->where('is_active', true)->orderBy('name')->pluck('name', 'id')),
                Toggle::make('blind')->label(__('Kor sayım (gözlənilən miqdar göstərilmir)'))->default(true)->inline(false),
                Select::make('location_ids')->label(__('Yerlər'))->multiple()->searchable()
                    ->helperText(__('Boş qalsa anbarın bütün aktiv yerləri sayılır.'))
                    ->options(fn (Get $get) => $get('warehouse_id')
                        ? Location::query()->where('warehouse_id', $get('warehouse_id'))->where('is_active', true)->orderBy('code')->pluck('code', 'id')
                        : [])
                    ->columnSpanFull(),
                Textarea::make('notes')->label(__('Qeyd'))->rows(2)->columnSpanFull(),
            ])->columnSpanFull(),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('number')->label(__('Nömrə'))->searchable()->weight('bold'),
                TextColumn::make('warehouse.name')->label(__('Anbar')),
                TextColumn::make('status')->label(__('Status'))->badge()
                    ->color(fn (string $state) => match ($state) { 'completed' => 'success', 'counting' => 'warning', 'cancelled' => 'danger', default => 'gray' })
                    ->formatStateUsing(fn (string $state) => static::statusOptions()[$state] ?? $state),
                IconColumn::make('blind')->label(__('Kor'))->boolean(),
                TextColumn::make('progress')->label(__('Sayılıb'))
                    ->getStateUsing(fn (CountSession $record) => $record->counted_count.' / '.$record->lines_count),
                TextColumn::make('created_at')->label(__('Yaradılıb'))->dateTime('d.m.Y H:i'),
                TextColumn::make('completed_at')->label(__('Tamamlanıb'))->dateTime('d.m.Y H:i')->placeholder('—'),
            ])
            ->recordActions([ViewAction::make()])
            ->defaultSort('id', 'desc');
    }

    public static function getRelations(): array
    {
        return [LinesRelationManager::class];
    }

    public static function getPages(): array
    {
        return [
            'index' => ListCountSessions::route('/'),
            'create' => CreateCountSession::route('/create'),
            'view' => ViewCountSession::route('/{record}'),
        ];
    }
}
