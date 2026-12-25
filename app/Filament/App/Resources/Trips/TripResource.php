<?php

namespace App\Filament\App\Resources\Trips;

use App\Enums\TripStatus;
use App\Filament\App\Resources\Trips\Pages\EditTrip;
use App\Filament\App\Resources\Trips\Pages\ListTrips;
use App\Filament\App\Resources\Trips\Pages\ViewTrip;
use App\Filament\App\Resources\Trips\RelationManagers\ExpensesRelationManager;
use App\Filament\App\Resources\Trips\RelationManagers\OrdersRelationManager;
use App\Filament\App\Resources\Trips\RelationManagers\StopsRelationManager;
use App\Filament\Support\TenantResource;
use App\Models\Driver;
use App\Models\Region;
use App\Models\Trip;
use App\Models\Vehicle;
use App\Services\Routing\PlanningException;
use App\Services\Routing\PlanningService;
use Filament\Schemas\Components\Utilities\Get;
use Illuminate\Support\Carbon;
use BackedEnum;
use Closure;
use Filament\Actions\Action;
use Filament\Actions\BulkAction;
use Filament\Actions\ViewAction;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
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
        return parent::getEloquentQuery()->with(['driver', 'vehicle', 'region', 'stops', 'orders:id,trip_id,salesman_code']);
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
                    ->options(fn (Get $get) => Driver::optionsFor(static::formDate($get)))->live()
                    ->helperText(fn (Get $get) => $get('driver_id')
                        ? app(PlanningService::class)->absenceWarning(Driver::query()->find($get('driver_id')), static::formDate($get)) : null),
                Select::make('vehicle_id')->label(__('Maşın'))->searchable()
                    ->options(fn () => Vehicle::query()->where('is_active', true)->orderBy('plate')->get()->mapWithKeys(fn ($v) => [$v->id => $v->label()])),
                DatePicker::make('planned_date')->label(__('Tarix'))->required()->live(),
                TextInput::make('reys_no')->label(__('Reys №'))->numeric()->integer()->minValue(1)->maxValue(20)->default(1),
                Select::make('region_id')->label(__('Region'))->options(fn () => Region::query()->active()->pluck('name', 'id')),
                Textarea::make('notes')->label(__('Qeyd'))->rows(2)->columnSpanFull(),
            ])->columnSpanFull(),
        ]);
    }

    private static function formDate(Get $get): Carbon
    {
        return rescue(fn () => Carbon::parse($get('planned_date') ?: today()), today(), false);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('number')->label(__('Qrup #'))->sortable()->weight('bold')
                    ->searchable(query: fn (Builder $query, string $search) => static::search($query, $search)),
                TextColumn::make('region.name')->label(__('Region'))->badge()->color('gray')->placeholder('—')->toggleable(),
                TextColumn::make('planned_date')->label(__('Tarix'))->date('d.m.Y')->sortable()
                    ->description(fn (Trip $record) => __('Reys :n', ['n' => $record->reys_no])),
                TextColumn::make('status')->label(__('Status'))->badge(),
                TextColumn::make('driver.name')->label(__('Sürücü'))->placeholder('—')
                    ->description(fn (Trip $record) => $record->driver?->code),
                TextColumn::make('salesmen')->label(__('Sat. nüm. kodu'))->toggleable()
                    ->getStateUsing(fn (Trip $record) => $record->orders->pluck('salesman_code')->filter()->unique()->sort()->implode(', ') ?: null)
                    ->placeholder('—')->wrap(),
                TextColumn::make('vehicle.plate')->label(__('Maşın'))->placeholder('—'),
                TextColumn::make('orders_count')->label(__('Sifariş'))->alignCenter()
                    ->description(fn (Trip $record) => $record->returns_count ? __(':n qaytarma', ['n' => $record->returns_count]) : null),
                TextColumn::make('stops_count')->label(__('Dayanacaq'))->alignCenter()->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('planned_distance_m')->label(__('Məsafə'))
                    ->formatStateUsing(fn ($state) => number_format($state / 1000, 1).' km')->alignEnd(),
                TextColumn::make('total_weight_kg')->label(__('Yük'))->alignEnd()
                    ->formatStateUsing(fn ($state, Trip $record) => number_format($state).' kq'.(($u = $record->weightUtilization()) !== null ? " ({$u}%)" : ''))
                    ->color(fn (Trip $record) => ($record->weightUtilization() ?? 0) > 100 ? 'danger' : null),
                TextColumn::make('total_amount')->label(__('Məbləğ'))->numeric(2)->alignEnd()->toggleable(),
                TextColumn::make('print_count')->label(__('Çap'))->badge()->alignCenter()
                    ->formatStateUsing(fn ($state, Trip $record) => $state ? "{$state}× ".__('çap') : ($record->status === TripStatus::Draft ? '—' : __('gözləyir')))
                    ->color(fn ($state, Trip $record) => $state ? 'info' : ($record->status === TripStatus::Draft ? 'gray' : 'warning'))
                    ->tooltip(fn (Trip $record) => $record->last_printed_at?->format('d.m.Y H:i')),
                TextColumn::make('progress')->label(__('İcra'))
                    ->getStateUsing(fn (Trip $record) => $record->status === TripStatus::Draft ? null
                        : $record->stops->filter(fn ($s) => $s->status->isDone())->count().' / '.$record->stops_count),
            ])
            ->filters([
                SelectFilter::make('region_id')->label(__('Region'))->options(fn () => Region::query()->active()->pluck('name', 'id')),
                SelectFilter::make('status')->label(__('Status'))->options(TripStatus::class)->multiple(),
                SelectFilter::make('driver_id')->label(__('Sürücü'))->searchable()
                    ->options(fn () => Driver::query()->orderBy('name')->get()->mapWithKeys(fn ($d) => [$d->id => "{$d->code} · {$d->name}"])),
                SelectFilter::make('printed')->label(__('Çap'))
                    ->options(['pending' => __('Çap gözləyir'), 'printed' => __('Çap edilmiş')])
                    ->query(fn (Builder $query, array $data) => match ($data['value'] ?? null) {
                        'pending' => $query->where('print_count', 0)->whereNotIn('status', [TripStatus::Draft->value, TripStatus::Cancelled->value]),
                        'printed' => $query->where('print_count', '>', 0),
                        default => $query,
                    }),
                Filter::make('planned_date')
                    ->schema([
                        DatePicker::make('from')->label(__('Tarix (dan)')),
                        DatePicker::make('until')->label(__('Tarix (dək)')),
                    ])
                    ->columns(2)
                    ->query(fn (Builder $query, array $data) => $query
                        ->when($data['from'] ?? null, fn ($q, $d) => $q->whereDate('planned_date', '>=', $d))
                        ->when($data['until'] ?? null, fn ($q, $d) => $q->whereDate('planned_date', '<=', $d))),
            ])
            ->recordActions([ViewAction::make()])
            ->recordUrl(fn (Trip $record) => static::getUrl('view', ['record' => $record]))
            ->toolbarActions([
                BulkAction::make('print')->label(__('Çap et'))->icon(Heroicon::OutlinedPrinter)
                    ->schema([
                        Select::make('kind')->label(__('Format'))->required()->default('all')->options([
                            'all' => __('Rut + anbar yükləmə'),
                            'route' => __('Rut (marşrut vərəqi)'),
                            'loading' => __('Anbar yükləmə vərəqi'),
                        ]),
                    ])
                    ->action(function (Collection $records, array $data, $livewire) {
                        $ids = $records->reject(fn (Trip $t) => in_array($t->status, [TripStatus::Draft, TripStatus::Cancelled], true))->pluck('id');
                        if ($ids->isEmpty()) {
                            Notification::make()->warning()->title(__('Seçilənlər arasında hazır reys yoxdur (qaralamalar çap olunmur).'))->send();

                            return;
                        }
                        if ($ids->count() < $records->count()) {
                            Notification::make()->warning()->title(__(':n qaralama reys çapdan çıxarıldı.', ['n' => $records->count() - $ids->count()]))->send();
                        }
                        $url = route('trips.print-batch', ['ids' => $ids->implode(','), 'kind' => $data['kind']]);
                        $livewire->js('window.open('.json_encode($url).", '_blank')");
                    }),
            ])
            ->defaultSort('planned_date', 'desc');
    }

    /**
     * Free-text search like the legacy list: trip number, driver, plate,
     * salesman codes, order (S407…) and waybill (S306…) numbers.
     */
    public static function search(Builder $query, string $search): Builder
    {
        $like = '%'.trim($search).'%';

        return $query->where(fn (Builder $query) => $query
            ->where('number', 'like', $like)
            ->orWhereHas('driver', fn (Builder $query) => $query->where('name', 'like', $like)->orWhere('code', 'like', $like))
            ->orWhereHas('vehicle', fn (Builder $query) => $query->where('plate', 'like', $like))
            ->orWhereHas('orders', fn (Builder $query) => $query->where('number', 'like', $like)
                ->orWhere('waybill_no', 'like', $like)->orWhere('salesman_code', 'like', $like)));
    }

    public static function getRelations(): array
    {
        return [OrdersRelationManager::class, StopsRelationManager::class, ExpensesRelationManager::class];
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
