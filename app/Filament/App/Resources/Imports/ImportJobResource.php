<?php

namespace App\Filament\App\Resources\Imports;

use App\Filament\App\Resources\Imports\Pages\CreateImportJob;
use App\Filament\App\Resources\Imports\Pages\ListImportJobs;
use App\Filament\Support\TenantResource;
use App\Models\ImportJob;
use App\Services\Import\ImportService;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Radio;
use Filament\Forms\Components\Toggle;
use Filament\Infolists\Components\RepeatableEntry;
use Filament\Infolists\Components\TextEntry;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use UnitEnum;

class ImportJobResource extends TenantResource
{
    protected static ?string $model = ImportJob::class;

    protected static string $permission = 'imports';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedArrowUpTray;

    protected static string|UnitEnum|null $navigationGroup = 'İnteqrasiya';

    protected static ?int $navigationSort = 30;

    protected const ABILITY_MAP = ['viewAny' => 'run', 'view' => 'run', 'create' => 'run'];

    public static function getModelLabel(): string
    {
        return __('İdxal');
    }

    public static function getPluralModelLabel(): string
    {
        return __('Excel idxalı');
    }

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            Section::make()->schema([
                Radio::make('type')->label(__('Nəyi idxal edirsiniz?'))->options(fn () => static::allowedTypes())->required(),
                FileUpload::make('file_path')->label(__('Fayl (.xlsx, .csv)'))->required()
                    ->disk('local')->directory('imports')->visibility('private')
                    ->acceptedFileTypes([
                        'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
                        'text/csv', 'text/plain', 'application/vnd.ms-excel',
                    ])
                    ->maxSize(20 * 1024)
                    ->storeFileNamesIn('original_name'),
                Toggle::make('dry_run')->label(__('Sınaq rejimi — yalnız yoxla, heç nə yazma')),
            ])->columnSpanFull(),
        ]);
    }

    /** Import types the user may run: each needs the entity's own import permission. */
    public static function allowedTypes(): array
    {
        $gate = ['customers' => 'customers.import', 'items' => 'items.import', 'warehouses' => 'warehouses.create', 'orders' => 'orders.import'];

        return array_filter(ImportService::typeLabels(), fn ($label, $type) => \Illuminate\Support\Facades\Gate::allows($gate[$type]), ARRAY_FILTER_USE_BOTH);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('created_at')->label(__('Tarix'))->dateTime('d.m.Y H:i'),
                TextColumn::make('type')->label(__('Növ'))->formatStateUsing(fn ($state) => ImportService::typeLabels()[$state] ?? $state),
                TextColumn::make('original_name')->label(__('Fayl'))->limit(40),
                IconColumn::make('dry_run')->label(__('Sınaq'))->boolean(),
                TextColumn::make('status')->label(__('Status'))->badge()->color(fn ($state) => match ($state) {
                    'completed' => 'success', 'failed' => 'danger', 'processing' => 'warning', default => 'gray',
                }),
                TextColumn::make('total_rows')->label(__('Sətir')),
                TextColumn::make('created_count')->label(__('Yeni'))->color('success'),
                TextColumn::make('updated_count')->label(__('Yenilənən'))->color('info'),
                TextColumn::make('failed_count')->label(__('Xəta'))->color(fn ($state) => $state ? 'danger' : null),
                TextColumn::make('user.name')->label(__('İstifadəçi'))->toggleable(),
            ])
            ->recordActions([
                Action::make('errors')->label(__('Xətalar'))->icon(Heroicon::OutlinedExclamationTriangle)->color('danger')
                    ->visible(fn (ImportJob $r) => ! empty($r->errors))
                    ->schema([
                        RepeatableEntry::make('errors')->hiddenLabel()->schema([
                            TextEntry::make('row')->label(__('Sətir')),
                            TextEntry::make('message')->label(__('Xəta')),
                        ])->columns(2),
                    ])
                    ->modalSubmitAction(false),
            ])
            ->poll('5s')
            ->defaultSort('id', 'desc');
    }

    public static function getPages(): array
    {
        return [
            'index' => ListImportJobs::route('/'),
            'create' => CreateImportJob::route('/create'),
        ];
    }
}
