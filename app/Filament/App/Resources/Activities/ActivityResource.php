<?php

namespace App\Filament\App\Resources\Activities;

use App\Filament\App\Resources\Activities\Pages\ListActivities;
use App\Filament\Support\TenantResource;
use App\Models\Activity;
use BackedEnum;
use Filament\Actions\ViewAction;
use Filament\Infolists\Components\CodeEntry;
use Filament\Infolists\Components\TextEntry;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Filament\Forms\Components\DatePicker;
use Illuminate\Database\Eloquent\Builder;
use UnitEnum;

class ActivityResource extends TenantResource
{
    protected static ?string $model = Activity::class;

    protected static string $permission = 'audit_log';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedFingerPrint;

    protected static string|UnitEnum|null $navigationGroup = 'İdarəetmə';

    protected static ?int $navigationSort = 90;

    /** The audit trail is read-only for everyone. */
    protected const ABILITY_MAP = ['viewAny' => 'view', 'view' => 'view'];

    public static function getModelLabel(): string
    {
        return __('Audit qeydi');
    }

    public static function getPluralModelLabel(): string
    {
        return __('Audit jurnalı');
    }

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()->with('causer');
    }

    public static function infolist(Schema $schema): Schema
    {
        return $schema->components([
            TextEntry::make('created_at')->label(__('Tarix'))->dateTime('d.m.Y H:i:s'),
            TextEntry::make('causer.name')->label(__('İstifadəçi'))->placeholder(__('Sistem')),
            TextEntry::make('log_name')->label(__('Kateqoriya')),
            TextEntry::make('event')->label(__('Hadisə')),
            TextEntry::make('subject_type')->label(__('Obyekt'))->formatStateUsing(fn (?string $state) => $state ? class_basename($state) : null),
            TextEntry::make('subject_id')->label('ID'),
            CodeEntry::make('properties')->label(__('Dəyişikliklər'))->columnSpanFull()
                ->state(fn (Activity $record) => json_encode($record->properties, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE)),
        ])->columns(3);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('created_at')->label(__('Tarix'))->dateTime('d.m.Y H:i:s')->sortable(),
                TextColumn::make('causer.name')->label(__('İstifadəçi'))->placeholder(__('Sistem'))->searchable(),
                TextColumn::make('log_name')->label(__('Kateqoriya'))->badge(),
                TextColumn::make('event')->label(__('Hadisə'))->badge()->color(fn (?string $state) => match ($state) {
                    'deleted', 'login_failed', 'access_revoked' => 'danger',
                    'created' => 'success',
                    'updated' => 'warning',
                    default => 'gray',
                }),
                TextColumn::make('subject_type')->label(__('Obyekt'))
                    ->formatStateUsing(fn (?string $state) => $state ? class_basename($state) : '—')
                    ->description(fn (Activity $record) => $record->subject_id ? '#'.$record->subject_id : null),
                TextColumn::make('properties.ip')->label('IP')->toggleable(),
            ])
            ->filters([
                SelectFilter::make('log_name')->label(__('Kateqoriya'))
                    ->options(fn () => Activity::query()->distinct()->pluck('log_name', 'log_name')->filter()->all()),
                SelectFilter::make('event')->label(__('Hadisə'))
                    ->options(fn () => Activity::query()->distinct()->pluck('event', 'event')->filter()->all()),
                Filter::make('period')
                    ->schema([
                        DatePicker::make('from')->label(__('Başlanğıc')),
                        DatePicker::make('until')->label(__('Son')),
                    ])
                    ->query(fn (Builder $query, array $data) => $query
                        ->when($data['from'] ?? null, fn ($q, $d) => $q->whereDate('created_at', '>=', $d))
                        ->when($data['until'] ?? null, fn ($q, $d) => $q->whereDate('created_at', '<=', $d))),
            ])
            ->recordActions([ViewAction::make()])
            ->defaultSort('id', 'desc');
    }

    public static function getPages(): array
    {
        return ['index' => ListActivities::route('/')];
    }
}
