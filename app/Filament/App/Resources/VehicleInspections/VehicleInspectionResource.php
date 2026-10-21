<?php

namespace App\Filament\App\Resources\VehicleInspections;

use App\Filament\App\Resources\FuelLogs\FuelLogResource;
use App\Filament\App\Resources\VehicleInspections\Pages\ListVehicleInspections;
use App\Filament\App\Resources\VehicleInspections\Pages\ViewVehicleInspection;
use App\Filament\Support\TenantResource;
use App\Models\VehicleInspection;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Actions\ViewAction;
use Filament\Forms\Components\Textarea;
use Filament\Infolists\Components\RepeatableEntry;
use Filament\Infolists\Components\RepeatableEntry\TableColumn;
use Filament\Infolists\Components\TextEntry;
use Filament\Infolists\Components\ViewEntry;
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

class VehicleInspectionResource extends TenantResource
{
    protected static ?string $model = VehicleInspection::class;

    protected static string $permission = 'inspections';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedClipboardDocumentCheck;

    protected static string|UnitEnum|null $navigationGroup = 'Avtopark';

    protected static ?int $navigationSort = 60;

    /** Inspections are created by drivers in the mobile app only. */
    protected const ABILITY_MAP = ['viewAny' => 'view', 'view' => 'view', 'update' => 'update'];

    public const STATUSES = ['ok' => 'Qaydasındadır', 'defect' => 'Qüsur var', 'resolved' => 'Həll edilib'];

    public static function getModelLabel(): string
    {
        return __('Texniki baxış');
    }

    public static function getPluralModelLabel(): string
    {
        return __('Texniki baxışlar (DVIR)');
    }

    public static function getNavigationBadge(): ?string
    {
        $open = VehicleInspection::query()->where('status', 'defect')->count();

        return $open ? (string) $open : null;
    }

    public static function getNavigationBadgeColor(): ?string
    {
        return 'danger';
    }

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()->with(['vehicle', 'driver', 'workOrder', 'resolver']);
    }

    public static function statusColor(string $state): string
    {
        return match ($state) {
            'ok' => 'success', 'defect' => 'danger', default => 'gray',
        };
    }

    public static function infolist(Schema $schema): Schema
    {
        return $schema->columns(3)->components([
            Section::make()->columnSpanFull()->columns(4)->schema([
                TextEntry::make('created_at')->label(__('Tarix'))->dateTime('d.m.Y H:i'),
                TextEntry::make('vehicle.plate')->label(__('Maşın')),
                TextEntry::make('driver.name')->label(__('Sürücü'))->placeholder('—'),
                TextEntry::make('type')->label(__('Növ'))
                    ->formatStateUsing(fn (string $state) => $state === 'pre_trip' ? __('Reysdən əvvəl') : __('Reysdən sonra')),
                TextEntry::make('odometer_km')->label(__('Speedometr (km)'))->numeric()->placeholder('—'),
                TextEntry::make('status')->label(__('Status'))->badge()
                    ->formatStateUsing(fn (string $state) => __(self::STATUSES[$state] ?? $state))
                    ->color(fn (string $state) => self::statusColor($state)),
                TextEntry::make('workOrder.title')->label(__('İş sifarişi'))->placeholder('—'),
                TextEntry::make('resolution_note')->label(__('Həll qeydi'))->placeholder('—')
                    ->helperText(fn (VehicleInspection $record) => $record->resolved_at
                        ? $record->resolved_at->format('d.m.Y H:i').' · '.($record->resolver?->name ?? '') : null),
            ]),
            Section::make(__('Yoxlama siyahısı'))->columnSpan(2)->schema([
                RepeatableEntry::make('checklist')->hiddenLabel()->table([
                    TableColumn::make(__('Bənd')),
                    TableColumn::make(__('Vəziyyət')),
                    TableColumn::make(__('Qeyd')),
                ])->schema([
                    TextEntry::make('label'),
                    TextEntry::make('ok')->badge()
                        ->formatStateUsing(fn ($state) => $state ? __('Qaydasında') : __('Qüsur'))
                        ->color(fn ($state) => $state ? 'success' : 'danger'),
                    TextEntry::make('note')->placeholder('—'),
                ]),
            ]),
            Section::make(__('Fotolar'))->columnSpan(1)
                ->visible(fn (VehicleInspection $record) => ! empty($record->photo_paths))
                ->schema([
                    ViewEntry::make('photos')->hiddenLabel()->view('filament.app.inspection-photos')
                        ->state(fn (VehicleInspection $record) => collect($record->photo_paths ?? [])->keys()
                            ->map(fn ($i) => route('fleet.inspection-photo', [$record, $i]))->all()),
                ]),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('created_at')->label(__('Tarix'))->dateTime('d.m.Y H:i')->sortable(),
                TextColumn::make('vehicle.plate')->label(__('Maşın'))->searchable(),
                TextColumn::make('driver.name')->label(__('Sürücü'))->placeholder('—'),
                TextColumn::make('type')->label(__('Növ'))
                    ->formatStateUsing(fn (string $state) => $state === 'pre_trip' ? __('Reysdən əvvəl') : __('Reysdən sonra')),
                TextColumn::make('odometer_km')->label(__('Km'))->numeric()->placeholder('—'),
                IconColumn::make('has_defects')->label(__('Qüsur'))->boolean()->trueColor('danger')->falseColor('success')
                    ->trueIcon(Heroicon::OutlinedExclamationTriangle)->falseIcon(Heroicon::OutlinedCheckCircle),
                TextColumn::make('status')->label(__('Status'))->badge()
                    ->formatStateUsing(fn (string $state) => __(self::STATUSES[$state] ?? $state))
                    ->color(fn (string $state) => self::statusColor($state)),
            ])
            ->filters([
                SelectFilter::make('status')->label(__('Status'))->options(fn () => array_map('__', self::STATUSES)),
                SelectFilter::make('vehicle_id')->label(__('Maşın'))->options(fn () => FuelLogResource::vehicleOptions()),
            ])
            ->recordActions([
                ViewAction::make(),
                static::resolveAction(),
            ])
            ->defaultSort('created_at', 'desc');
    }

    public static function resolveAction(): Action
    {
        return Action::make('resolve')->label(__('Həll edildi'))->icon(Heroicon::OutlinedCheckBadge)->color('success')
            ->visible(fn (VehicleInspection $record) => $record->status === 'defect' && static::canPermission('update'))
            ->schema([Textarea::make('resolution_note')->label(__('Qeyd'))->required()->rows(3)])
            ->action(function (VehicleInspection $record, array $data) {
                $record->forceFill([
                    'status' => 'resolved',
                    'resolved_by' => auth()->id(),
                    'resolved_at' => now(),
                    'resolution_note' => $data['resolution_note'],
                ])->save();
                activity('fleet')->performedOn($record)->event('inspection_resolved')->log('inspection_resolved');
                Notification::make()->success()->title(__('Qüsur həll edilmiş kimi qeyd olundu'))->send();
            });
    }

    public static function getPages(): array
    {
        return [
            'index' => ListVehicleInspections::route('/'),
            'view' => ViewVehicleInspection::route('/{record}'),
        ];
    }
}
