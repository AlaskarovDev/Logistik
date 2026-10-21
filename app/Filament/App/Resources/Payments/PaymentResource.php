<?php

namespace App\Filament\App\Resources\Payments;

use App\Filament\App\Resources\Payments\Pages\ListPayments;
use App\Filament\Support\TenantResource;
use App\Models\Driver;
use App\Models\Payment;
use BackedEnum;
use Filament\Forms\Components\DatePicker;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\Summarizers\Sum;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use UnitEnum;

class PaymentResource extends TenantResource
{
    protected static ?string $model = Payment::class;

    protected static string $permission = 'payments';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedBanknotes;

    protected static string|UnitEnum|null $navigationGroup = 'Əməliyyatlar';

    protected static ?int $navigationSort = 60;

    protected const ABILITY_MAP = ['viewAny' => 'view', 'view' => 'view'];

    public static function getModelLabel(): string
    {
        return __('Ödəniş');
    }

    public static function getPluralModelLabel(): string
    {
        return __('Ödənişlər (COD)');
    }

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()->with(['driver', 'customer', 'order', 'trip']);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('collected_at')->label(__('Tarix'))->dateTime('d.m.Y H:i')->sortable(),
                TextColumn::make('driver.name')->label(__('Sürücü'))->searchable(),
                TextColumn::make('customer.name')->label(__('Müştəri'))->searchable()->limit(30),
                TextColumn::make('order.number')->label(__('Sifariş'))->placeholder(__('bir neçə')),
                TextColumn::make('trip.number')->label(__('Reys'))->toggleable(),
                TextColumn::make('method')->label(__('Üsul'))->badge()
                    ->formatStateUsing(fn ($state) => ['cash' => __('Nağd'), 'card' => __('Kart'), 'transfer' => __('Köçürmə')][$state] ?? $state),
                TextColumn::make('amount')->label(__('Məbləğ'))->numeric(2)->alignEnd()
                    ->summarize(Sum::make()->label(__('Cəmi'))->numeric(2)),
                TextColumn::make('status')->label(__('Status'))->badge()
                    ->color(fn ($state) => $state === Payment::STATUS_HANDED_OVER ? 'success' : 'warning')
                    ->formatStateUsing(fn ($state) => $state === Payment::STATUS_HANDED_OVER ? __('Təhvil verilib') : __('Sürücüdədir')),
            ])
            ->filters([
                SelectFilter::make('driver_id')->label(__('Sürücü'))->options(fn () => Driver::query()->orderBy('name')->pluck('name', 'id')),
                SelectFilter::make('status')->label(__('Status'))
                    ->options([Payment::STATUS_COLLECTED => __('Sürücüdədir'), Payment::STATUS_HANDED_OVER => __('Təhvil verilib')]),
                SelectFilter::make('method')->label(__('Üsul'))->options(['cash' => __('Nağd'), 'card' => __('Kart'), 'transfer' => __('Köçürmə')]),
                Filter::make('period')
                    ->schema([DatePicker::make('from')->label(__('Başlanğıc')), DatePicker::make('until')->label(__('Son'))])
                    ->query(fn (Builder $query, array $data) => $query
                        ->when($data['from'] ?? null, fn ($q, $d) => $q->whereDate('collected_at', '>=', $d))
                        ->when($data['until'] ?? null, fn ($q, $d) => $q->whereDate('collected_at', '<=', $d))),
            ])
            ->defaultSort('collected_at', 'desc');
    }

    public static function getPages(): array
    {
        return ['index' => ListPayments::route('/')];
    }
}
