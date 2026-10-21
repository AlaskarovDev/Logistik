<?php

namespace App\Filament\App\Resources\WorkOrders;

use App\Filament\App\Resources\FuelLogs\FuelLogResource;
use App\Filament\App\Resources\WorkOrders\Pages\CreateWorkOrder;
use App\Filament\App\Resources\WorkOrders\Pages\EditWorkOrder;
use App\Filament\App\Resources\WorkOrders\Pages\ListWorkOrders;
use App\Filament\Support\TenantResource;
use App\Models\MaintenanceSchedule;
use App\Models\WorkOrder;
use App\Services\Fleet\FleetService;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\Summarizers\Sum;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use UnitEnum;

class WorkOrderResource extends TenantResource
{
    protected static ?string $model = WorkOrder::class;

    protected static string $permission = 'fleet';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedWrenchScrewdriver;

    protected static string|UnitEnum|null $navigationGroup = 'Avtopark';

    protected static ?int $navigationSort = 30;

    public static function getModelLabel(): string
    {
        return __('İş sifarişi');
    }

    public static function getPluralModelLabel(): string
    {
        return __('Təmir və servis');
    }

    public static function getNavigationBadge(): ?string
    {
        $open = WorkOrder::query()->whereIn('status', ['planned', 'in_progress'])->count();

        return $open ? (string) $open : null;
    }

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()->with(['vehicle', 'schedule']);
    }

    public static function canEdit(Model $record): bool
    {
        return in_array($record->status, ['planned', 'in_progress'], true) && parent::canEdit($record);
    }

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            Section::make()->columns(3)->schema([
                Select::make('vehicle_id')->label(__('Maşın'))->options(fn () => FuelLogResource::vehicleOptions())->searchable()->required()->live(),
                Select::make('type')->label(__('Növ'))->options(fn () => array_map('__', WorkOrder::TYPES))->default('service')->required(),
                Select::make('maintenance_schedule_id')->label(__('Servis cədvəli'))
                    ->options(fn (Get $get) => MaintenanceSchedule::query()->where('vehicle_id', $get('vehicle_id'))->pluck('name', 'id')),
                TextInput::make('title')->label(__('Başlıq'))->required()->maxLength(200)->columnSpan(2),
                DatePicker::make('scheduled_at')->label(__('Planlanan tarix')),
                Textarea::make('description')->label(__('Təsvir'))->rows(3)->columnSpanFull(),
                TextInput::make('odometer_km')->label(__('Speedometr (km)'))->numeric()->minValue(0),
                TextInput::make('cost')->label(__('Xərc'))->numeric()->minValue(0),
                TextInput::make('vendor')->label(__('Servis / usta'))->maxLength(120),
            ])->columnSpanFull(),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('id')->label('#')->sortable(),
                TextColumn::make('vehicle.plate')->label(__('Maşın'))->searchable(),
                TextColumn::make('title')->label(__('Başlıq'))->searchable()->limit(40)
                    ->description(fn (WorkOrder $record) => $record->schedule?->name),
                TextColumn::make('type')->label(__('Növ'))->badge()->color('gray')
                    ->formatStateUsing(fn (string $state) => __(WorkOrder::TYPES[$state] ?? $state)),
                TextColumn::make('status')->label(__('Status'))->badge()
                    ->formatStateUsing(fn (string $state) => __(WorkOrder::STATUSES[$state] ?? $state))
                    ->color(fn (string $state) => match ($state) {
                        'planned' => 'gray', 'in_progress' => 'warning', 'done' => 'success', default => 'danger',
                    }),
                TextColumn::make('scheduled_at')->label(__('Plan'))->date('d.m.Y')->sortable()->placeholder('—'),
                TextColumn::make('completed_at')->label(__('Tamamlanıb'))->dateTime('d.m.Y')->placeholder('—'),
                TextColumn::make('cost')->label(__('Xərc'))->numeric(2)->alignEnd()->summarize(Sum::make()->numeric(2)),
            ])
            ->filters([
                SelectFilter::make('status')->label(__('Status'))->options(fn () => array_map('__', WorkOrder::STATUSES))->multiple(),
                SelectFilter::make('vehicle_id')->label(__('Maşın'))->options(fn () => FuelLogResource::vehicleOptions()),
                SelectFilter::make('type')->label(__('Növ'))->options(fn () => array_map('__', WorkOrder::TYPES)),
            ])
            ->recordActions([
                EditAction::make(),
                ActionGroup::make([
                    Action::make('start')->label(__('İcraya başla'))->icon(Heroicon::OutlinedPlay)
                        ->visible(fn (WorkOrder $record) => $record->status === 'planned' && static::canPermission('update'))
                        ->action(fn (WorkOrder $record) => app(FleetService::class)->startWorkOrder($record)),
                    Action::make('complete')->label(__('Tamamla'))->icon(Heroicon::OutlinedCheckCircle)->color('success')
                        ->visible(fn (WorkOrder $record) => in_array($record->status, ['planned', 'in_progress'], true) && static::canPermission('update'))
                        ->schema([
                            TextInput::make('odometer_km')->label(__('Speedometr (km)'))->numeric()->minValue(0)
                                ->default(fn (WorkOrder $record) => $record->odometer_km ?? $record->vehicle?->odometer_km),
                            TextInput::make('cost')->label(__('Xərc'))->numeric()->minValue(0)->default(fn (WorkOrder $record) => $record->cost),
                            TextInput::make('vendor')->label(__('Servis / usta'))->default(fn (WorkOrder $record) => $record->vendor),
                        ])
                        ->action(function (WorkOrder $record, array $data) {
                            app(FleetService::class)->completeWorkOrder(
                                $record,
                                isset($data['odometer_km']) ? (int) $data['odometer_km'] : null,
                                isset($data['cost']) ? (float) $data['cost'] : null,
                                $data['vendor'] ?? null,
                            );
                            Notification::make()->success()->title(__('İş sifarişi tamamlandı'))->send();
                        }),
                    Action::make('cancel')->label(__('Ləğv et'))->icon(Heroicon::OutlinedXCircle)->color('danger')
                        ->requiresConfirmation()
                        ->visible(fn (WorkOrder $record) => in_array($record->status, ['planned', 'in_progress'], true) && static::canPermission('update'))
                        ->action(fn (WorkOrder $record) => $record->update(['status' => 'cancelled'])),
                    DeleteAction::make(),
                ]),
            ])
            ->defaultSort('id', 'desc');
    }

    public static function getPages(): array
    {
        return [
            'index' => ListWorkOrders::route('/'),
            'create' => CreateWorkOrder::route('/create'),
            'edit' => EditWorkOrder::route('/{record}/edit'),
        ];
    }
}
