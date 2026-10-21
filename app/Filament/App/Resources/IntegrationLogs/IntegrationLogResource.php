<?php

namespace App\Filament\App\Resources\IntegrationLogs;

use App\Filament\App\Resources\IntegrationLogs\Pages\ListIntegrationLogs;
use App\Filament\Support\TenantResource;
use App\Models\IntegrationLog;
use BackedEnum;
use Filament\Actions\ViewAction;
use Filament\Infolists\Components\CodeEntry;
use Filament\Infolists\Components\TextEntry;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use UnitEnum;

class IntegrationLogResource extends TenantResource
{
    protected static ?string $model = IntegrationLog::class;

    protected static string $permission = 'integrations';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedQueueList;

    protected static string|UnitEnum|null $navigationGroup = 'İnteqrasiya';

    protected static ?int $navigationSort = 40;

    protected const ABILITY_MAP = ['viewAny' => 'view', 'view' => 'view'];

    public static function getModelLabel(): string
    {
        return __('Jurnal qeydi');
    }

    public static function getPluralModelLabel(): string
    {
        return __('İnteqrasiya jurnalı');
    }

    public static function infolist(Schema $schema): Schema
    {
        return $schema->columns(3)->components([
            TextEntry::make('created_at')->label(__('Tarix'))->dateTime('d.m.Y H:i:s'),
            TextEntry::make('action')->label(__('Əməliyyat')),
            TextEntry::make('status')->label(__('Status'))->badge(),
            TextEntry::make('apiClient.name')->label(__('API açarı'))->placeholder('—'),
            TextEntry::make('external_id')->label(__('Xarici ID'))->placeholder('—'),
            TextEntry::make('http_status')->label('HTTP')->placeholder('—'),
            TextEntry::make('message')->label(__('Mesaj'))->columnSpanFull()->placeholder('—'),
            CodeEntry::make('payload')->label('Payload')->columnSpanFull()
                ->state(fn (IntegrationLog $r) => $r->payload ? json_encode($r->payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE) : '—'),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('created_at')->label(__('Tarix'))->dateTime('d.m.Y H:i:s')->sortable(),
                TextColumn::make('direction')->label(__('İstiqamət'))->badge()->color('gray'),
                TextColumn::make('channel')->label(__('Kanal'))->badge()->color('gray'),
                TextColumn::make('action')->label(__('Əməliyyat'))->searchable(),
                TextColumn::make('external_id')->label(__('Xarici ID'))->searchable()->placeholder('—'),
                TextColumn::make('status')->label(__('Status'))->badge()->color(fn ($state) => $state === 'ok' ? 'success' : 'danger'),
                TextColumn::make('http_status')->label('HTTP'),
                TextColumn::make('duration_ms')->label('ms')->toggleable(),
                TextColumn::make('message')->label(__('Mesaj'))->limit(60)->toggleable(),
            ])
            ->filters([
                SelectFilter::make('status')->options(['ok' => 'ok', 'error' => 'error']),
                SelectFilter::make('channel')->options(['api' => 'api', 'webhook' => 'webhook', 'import' => 'import', 'connector' => 'connector']),
            ])
            ->recordActions([ViewAction::make()])
            ->defaultSort('id', 'desc');
    }

    public static function getPages(): array
    {
        return ['index' => ListIntegrationLogs::route('/')];
    }
}
