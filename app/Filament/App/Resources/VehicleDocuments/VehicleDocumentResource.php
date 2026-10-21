<?php

namespace App\Filament\App\Resources\VehicleDocuments;

use App\Filament\App\Resources\FuelLogs\FuelLogResource;
use App\Filament\App\Resources\VehicleDocuments\Pages\CreateVehicleDocument;
use App\Filament\App\Resources\VehicleDocuments\Pages\EditVehicleDocument;
use App\Filament\App\Resources\VehicleDocuments\Pages\ListVehicleDocuments;
use App\Filament\Support\TenantResource;
use App\Models\VehicleDocument;
use App\Support\Tenancy\CurrentTenant;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use UnitEnum;

class VehicleDocumentResource extends TenantResource
{
    protected static ?string $model = VehicleDocument::class;

    protected static string $permission = 'fleet';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedDocumentText;

    protected static string|UnitEnum|null $navigationGroup = 'Avtopark';

    protected static ?int $navigationSort = 50;

    public static function getModelLabel(): string
    {
        return __('Sənəd');
    }

    public static function getPluralModelLabel(): string
    {
        return __('Maşın sənədləri');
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
                Select::make('type')->label(__('Növ'))->options(fn () => array_map('__', VehicleDocument::TYPES))->required(),
                TextInput::make('number')->label(__('Nömrə'))->maxLength(80),
                DatePicker::make('issued_at')->label(__('Verilmə tarixi')),
                DatePicker::make('expires_at')->label(__('Bitmə tarixi')),
                FileUpload::make('file_path')->label(__('Fayl (PDF / şəkil)'))
                    ->disk('local')->visibility('private')
                    ->directory(fn () => 'fleet-docs/'.app(CurrentTenant::class)->id())
                    ->acceptedFileTypes(['application/pdf', 'image/jpeg', 'image/png', 'image/webp'])
                    ->maxSize(10 * 1024),
                Textarea::make('note')->label(__('Qeyd'))->rows(2)->columnSpanFull(),
            ])->columnSpanFull(),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('vehicle.plate')->label(__('Maşın'))->searchable()->sortable(),
                TextColumn::make('type')->label(__('Növ'))->badge()->color('gray')
                    ->formatStateUsing(fn (string $state) => __(VehicleDocument::TYPES[$state] ?? $state)),
                TextColumn::make('number')->label(__('Nömrə'))->searchable()->placeholder('—'),
                TextColumn::make('expires_at')->label(__('Bitir'))->date('d.m.Y')->sortable()->placeholder('—')
                    ->color(fn (VehicleDocument $record) => match (true) {
                        $record->expires_at === null => null,
                        $record->expires_at->isPast() => 'danger',
                        $record->expires_at->lte(today()->addDays(30)) => 'warning',
                        default => null,
                    })
                    ->description(fn (VehicleDocument $record) => $record->expires_at
                        ? __(':n gün', ['n' => (int) today()->diffInDays($record->expires_at, false)]) : null),
            ])
            ->filters([
                SelectFilter::make('vehicle_id')->label(__('Maşın'))->options(fn () => FuelLogResource::vehicleOptions()),
                SelectFilter::make('type')->label(__('Növ'))->options(fn () => array_map('__', VehicleDocument::TYPES)),
                Filter::make('expiring')->label(__('30 gün ərzində bitənlər'))
                    ->query(fn (Builder $query) => $query->whereNotNull('expires_at')->whereDate('expires_at', '<=', today()->addDays(30))),
            ])
            ->recordActions([
                Action::make('file')->label(__('Fayl'))->icon(Heroicon::OutlinedPaperClip)->color('gray')
                    ->visible(fn (VehicleDocument $record) => filled($record->file_path))
                    ->url(fn (VehicleDocument $record) => route('fleet.document', $record), shouldOpenInNewTab: true),
                EditAction::make(),
                DeleteAction::make(),
            ])
            ->defaultSort('expires_at');
    }

    public static function getPages(): array
    {
        return [
            'index' => ListVehicleDocuments::route('/'),
            'create' => CreateVehicleDocument::route('/create'),
            'edit' => EditVehicleDocument::route('/{record}/edit'),
        ];
    }
}
