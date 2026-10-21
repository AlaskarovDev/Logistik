<?php

namespace App\Filament\App\Resources\MaintenanceSchedules;

use App\Filament\App\Resources\FuelLogs\FuelLogResource;
use App\Filament\App\Resources\MaintenanceSchedules\Pages\CreateMaintenanceSchedule;
use App\Filament\App\Resources\MaintenanceSchedules\Pages\EditMaintenanceSchedule;
use App\Filament\App\Resources\MaintenanceSchedules\Pages\ListMaintenanceSchedules;
use App\Filament\Support\TenantResource;
use App\Models\MaintenanceSchedule;
use App\Models\WorkOrder;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use UnitEnum;

class MaintenanceScheduleResource extends TenantResource
{
    protected static ?string $model = MaintenanceSchedule::class;

    protected static string $permission = 'fleet';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedCalendarDays;

    protected static string|UnitEnum|null $navigationGroup = 'Avtopark';

    protected static ?int $navigationSort = 40;

    public static function getModelLabel(): string
    {
        return __('Servis cədvəli');
    }

    public static function getPluralModelLabel(): string
    {
        return __('Planlı servislər');
    }

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()->with('vehicle');
    }

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            Section::make()->columns(3)->schema([
                Select::make('vehicle_id')->label(__('Maşın'))->options(fn () => FuelLogResource::vehicleOptions())->searchable()->required(),
                TextInput::make('name')->label(__('Ad'))->required()->maxLength(120)->placeholder(__('Yağ dəyişmə')),
                Toggle::make('is_active')->label(__('Aktiv'))->default(true)->inline(false),
                TextInput::make('interval_km')->label(__('Hər neçə km'))->numeric()->minValue(1)
                    ->requiredWithout('interval_days'),
                TextInput::make('interval_days')->label(__('Hər neçə gün'))->numeric()->minValue(1)
                    ->requiredWithout('interval_km'),
                DatePicker::make('last_done_at')->label(__('Son icra tarixi')),
                TextInput::make('last_done_km')->label(__('Son icra km'))->numeric()->minValue(0),
            ])->columnSpanFull(),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('vehicle.plate')->label(__('Maşın'))->searchable()->sortable(),
                TextColumn::make('name')->label(__('Servis'))->searchable(),
                TextColumn::make('interval')->label(__('İnterval'))
                    ->getStateUsing(fn (MaintenanceSchedule $record) => collect([
                        $record->interval_km ? number_format($record->interval_km).' km' : null,
                        $record->interval_days ? $record->interval_days.' '.__('gün') : null,
                    ])->filter()->implode(' / ')),
                TextColumn::make('next_due')->label(__('Növbəti'))
                    ->getStateUsing(fn (MaintenanceSchedule $record) => collect([
                        $record->nextDueKm() !== null ? number_format($record->nextDueKm()).' km' : null,
                        $record->nextDueDate()?->format('d.m.Y'),
                    ])->filter()->implode(' / ') ?: '—')
                    ->description(fn (MaintenanceSchedule $record) => __('Hazırda: :km km', ['km' => number_format((int) $record->vehicle?->odometer_km)]))
                    ->color(fn (MaintenanceSchedule $record) => $record->isDue((int) $record->vehicle?->odometer_km) ? 'danger' : null)
                    ->weight(fn (MaintenanceSchedule $record) => $record->isDue((int) $record->vehicle?->odometer_km) ? 'bold' : null),
                IconColumn::make('is_active')->label(__('Aktiv'))->boolean(),
            ])
            ->filters([
                SelectFilter::make('vehicle_id')->label(__('Maşın'))->options(fn () => FuelLogResource::vehicleOptions()),
            ])
            ->recordActions([
                Action::make('workOrder')->label(__('İş sifarişi aç'))->icon(Heroicon::OutlinedWrenchScrewdriver)
                    ->visible(fn () => static::canPermission('create'))
                    ->action(function (MaintenanceSchedule $record) {
                        WorkOrder::query()->create([
                            'vehicle_id' => $record->vehicle_id,
                            'maintenance_schedule_id' => $record->id,
                            'type' => 'service',
                            'title' => $record->name,
                            'scheduled_at' => today(),
                            'created_by' => auth()->id(),
                        ]);
                        Notification::make()->success()->title(__('İş sifarişi yaradıldı'))->send();
                    }),
                EditAction::make(),
                DeleteAction::make(),
            ])
            ->defaultSort('vehicle_id');
    }

    public static function getPages(): array
    {
        return [
            'index' => ListMaintenanceSchedules::route('/'),
            'create' => CreateMaintenanceSchedule::route('/create'),
            'edit' => EditMaintenanceSchedule::route('/{record}/edit'),
        ];
    }
}
