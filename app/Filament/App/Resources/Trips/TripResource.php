<?php

namespace App\Filament\App\Resources\Trips;

use App\Enums\TripStatus;
use App\Filament\App\Resources\Trips\Pages\EditTrip;
use App\Filament\App\Resources\Trips\Pages\ListTrips;
use App\Filament\App\Resources\Trips\Pages\ViewTrip;
use App\Filament\App\Resources\Trips\RelationManagers\StopsRelationManager;
use App\Filament\Support\TenantResource;
use App\Models\Driver;
use App\Models\Trip;
use App\Models\Vehicle;
use App\Services\Routing\PlanningException;
use App\Services\Routing\PlanningService;
use BackedEnum;
use Closure;
use Filament\Actions\Action;
use Filament\Actions\ViewAction;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use UnitEnum;

class TripResource extends TenantResource
{
    protected static ?string $model = Trip::class;

    protected static string $permission = 'trips';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedTruck;

    protected static string|UnitEnum|null $navigationGroup = 'Əməliyyatlar';

    protected static ?int $navigationSort = 20;

    protected static ?string $recordTitleAttribute = 'number';

    public static function getModelLabel(): string
    {
        return __('Reys');
    }

    public static function getPluralModelLabel(): string
    {
        return __('Reyslər');
    }

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()->with(['driver', 'vehicle', 'stops']);
    }

    public static function canEdit(Model $record): bool
    {
        return $record->status->isEditable() && parent::canEdit($record);
    }

    public static function canCreate(): bool
    {
        return false; // trips are created from the planning board
    }

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            Section::make()->columns(2)->schema([
                Select::make('driver_id')->label(__('Sürücü'))->searchable()
                    ->options(fn () => Driver::query()->where('is_active', true)->orderBy('name')->pluck('name', 'id')),
                Select::make('vehicle_id')->label(__('Maşın'))->searchable()
                    ->options(fn () => Vehicle::query()->where('is_active', true)->orderBy('plate')->get()->mapWithKeys(fn ($v) => [$v->id => $v->label()])),
                DatePicker::make('planned_date')->label(__('Tarix'))->required(),
                Textarea::make('notes')->label(__('Qeyd'))->rows(2)->columnSpanFull(),
            ])->columnSpanFull(),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('number')->label(__('Nömrə'))->searchable()->sortable()->weight('bold'),
                TextColumn::make('planned_date')->label(__('Tarix'))->date('d.m.Y')->sortable(),
                TextColumn::make('status')->label(__('Status'))->badge(),
                TextColumn::make('driver.name')->label(__('Sürücü'))->placeholder('—')->searchable(),
                TextColumn::make('vehicle.plate')->label(__('Maşın'))->placeholder('—'),
                TextColumn::make('stops_count')->label(__('Dayanacaq'))->alignCenter(),
                TextColumn::make('planned_distance_m')->label(__('Məsafə'))
                    ->formatStateUsing(fn ($state) => number_format($state / 1000, 1).' km')->alignEnd(),
                TextColumn::make('total_weight_kg')->label(__('Yük'))->alignEnd()
                    ->formatStateUsing(fn ($state, Trip $record) => number_format($state).' kq'.(($u = $record->weightUtilization()) !== null ? " ({$u}%)" : ''))
                    ->color(fn (Trip $record) => ($record->weightUtilization() ?? 0) > 100 ? 'danger' : null),
                TextColumn::make('total_amount')->label(__('Məbləğ'))->numeric(2)->alignEnd()->toggleable(),
                TextColumn::make('progress')->label(__('İcra'))
                    ->getStateUsing(fn (Trip $record) => $record->status === TripStatus::Draft ? null
                        : $record->stops->filter(fn ($s) => $s->status->isDone())->count().' / '.$record->stops_count),
            ])
            ->filters([
                SelectFilter::make('status')->label(__('Status'))->options(TripStatus::class)->multiple(),
                SelectFilter::make('driver_id')->label(__('Sürücü'))
                    ->options(fn () => Driver::query()->orderBy('name')->pluck('name', 'id')),
                Filter::make('planned_date')
                    ->schema([DatePicker::make('date')->label(__('Tarix'))])
                    ->query(fn (Builder $query, array $data) => $query->when($data['date'] ?? null, fn ($q, $d) => $q->whereDate('planned_date', $d))),
            ])
            ->recordActions([ViewAction::make()])
            ->defaultSort('planned_date', 'desc');
    }

    public static function getRelations(): array
    {
        return [StopsRelationManager::class];
    }

    public static function getPages(): array
    {
        return [
            'index' => ListTrips::route('/'),
            'view' => ViewTrip::route('/{record}'),
            'edit' => EditTrip::route('/{record}/edit'),
        ];
    }

    /** Wrap a PlanningService call with a user-facing notification. */
    public static function run(string $success, Closure $callback): void
    {
        try {
            $callback(app(PlanningService::class));
            Notification::make()->success()->title($success)->send();
        } catch (PlanningException $e) {
            Notification::make()->danger()->title($e->getMessage())->send();
        }
    }

    /** @return list<Action> */
    public static function lifecycleActions(): array
    {
        return [
            Action::make('print')->label(__('Çap'))->icon(Heroicon::OutlinedPrinter)->color('gray')
                ->url(fn (Trip $record) => route('trips.print', $record), shouldOpenInNewTab: true),
            Action::make('pickList')->label(__('Yığım vərəqi yarat'))->icon(Heroicon::OutlinedQueueList)->color('gray')
                ->visible(fn (Trip $record) => $record->status->isEditable()
                    && \Illuminate\Support\Facades\Gate::allows('picking.manage')
                    && ! \App\Models\Wms\PickList::query()->where('trip_id', $record->id)->whereNot('status', 'cancelled')->exists())
                ->requiresConfirmation()
                ->modalDescription(__('Reysin sifarişləri üçün stok FEFO üzrə rezerv ediləcək və anbarda yığım tapşırıqları yaranacaq.'))
                ->action(function (Trip $record) {
                    try {
                        $list = app(\App\Services\Wms\PickingService::class)->createForTrip($record, auth()->id());
                    } catch (\App\Services\Wms\StockException $e) {
                        Notification::make()->danger()->title($e->getMessage())->send();

                        return null;
                    }
                    $short = $list->tasks()->where('status', 'short')->count();
                    Notification::make()->title(__('Yığım vərəqi :n yaradıldı', ['n' => $list->number]))
                        ->body($short ? __(':s sətir üçün stok çatışmır.', ['s' => $short]) : null)
                        ->{$short ? 'warning' : 'success'}()->send();

                    $resource = 'App\\Filament\\App\\Resources\\Wms\\PickLists\\PickListResource';

                    return class_exists($resource) ? redirect($resource::getUrl('view', ['record' => $list])) : null;
                }),
            Action::make('optimize')->label(__('Optimallaşdır'))->icon(Heroicon::OutlinedSparkles)->color('gray')
                ->visible(fn (Trip $record) => $record->status->isEditable() && static::canPermission('plan'))
                ->action(fn (Trip $record) => static::run(__('Ardıcıllıq optimallaşdırıldı'), fn (PlanningService $p) => $p->optimize($record))),
            Action::make('ready')->label(__('Hazırdır'))->icon(Heroicon::OutlinedCheckBadge)
                ->visible(fn (Trip $record) => $record->status === TripStatus::Draft && static::canPermission('dispatch'))
                ->requiresConfirmation()
                ->modalDescription(__('Reys sürücünün tətbiqində görünəcək və anbarda yığım başlaya bilər.'))
                ->action(fn (Trip $record) => static::run(__('Reys hazırdır'), fn (PlanningService $p) => $p->markReady($record))),
            Action::make('draft')->label(__('Qaralamaya qaytar'))->icon(Heroicon::OutlinedArrowUturnLeft)->color('gray')
                ->visible(fn (Trip $record) => $record->status === TripStatus::Ready && static::canPermission('dispatch'))
                ->action(fn (Trip $record) => static::run(__('Reys qaralamaya qaytarıldı'), fn (PlanningService $p) => $p->backToDraft($record))),
            Action::make('start')->label(__('Yola sal'))->icon(Heroicon::OutlinedPlay)->color('warning')
                ->visible(fn (Trip $record) => $record->status === TripStatus::Ready && static::canPermission('dispatch'))
                ->requiresConfirmation()
                ->action(fn (Trip $record) => static::run(__('Reys yola salındı'), fn (PlanningService $p) => $p->start($record))),
            Action::make('complete')->label(__('Bağla'))->icon(Heroicon::OutlinedFlag)->color('success')
                ->visible(fn (Trip $record) => $record->status === TripStatus::InProgress && static::canPermission('dispatch'))
                ->requiresConfirmation()
                ->modalDescription(__('Tamamlanmamış dayanacaqlar "çatdırılmayıb" kimi bağlanacaq və sifarişlər planlamaya qayıdacaq.'))
                ->action(fn (Trip $record) => static::run(__('Reys bağlandı'), fn (PlanningService $p) => $p->complete($record, ['force' => true]))),
            Action::make('cancel')->label(__('Ləğv et'))->icon(Heroicon::OutlinedXCircle)->color('danger')
                ->visible(fn (Trip $record) => $record->status->isEditable() && static::canPermission('delete'))
                ->requiresConfirmation()
                ->modalDescription(__('Bütün sifarişlər planlamaya qayıdacaq.'))
                ->action(fn (Trip $record) => static::run(__('Reys ləğv edildi'), fn (PlanningService $p) => $p->cancel($record))),
        ];
    }
}
