<?php

namespace App\Filament\App\Resources\CustomerMessages;

use App\Filament\App\Resources\CustomerMessages\Pages\ListCustomerMessages;
use App\Filament\Support\TenantResource;
use App\Jobs\SendCustomerMessage;
use App\Models\CustomerMessage;
use App\Services\Messaging\CustomerNotifier;
use App\Support\Phone;
use App\Support\Tenancy\CurrentTenant;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use UnitEnum;

class CustomerMessageResource extends TenantResource
{
    protected static ?string $model = CustomerMessage::class;

    protected static string $permission = 'messages';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedEnvelope;

    protected static string|UnitEnum|null $navigationGroup = 'Əməliyyatlar';

    protected static ?int $navigationSort = 65;

    protected const ABILITY_MAP = ['viewAny' => 'view', 'view' => 'view'];

    public static function getModelLabel(): string
    {
        return __('Müştəri mesajı');
    }

    public static function getPluralModelLabel(): string
    {
        return __('Müştəri mesajları');
    }

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()->with(['customer', 'channel', 'stop.trip']);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('created_at')->label(__('Tarix'))->dateTime('d.m.Y H:i')->sortable(),
                TextColumn::make('customer.name')->label(__('Müştəri'))->searchable()->placeholder('—')
                    ->description(fn (CustomerMessage $m) => $m->phone),
                TextColumn::make('event')->label(__('Hadisə'))->badge()->color('gray')
                    ->formatStateUsing(fn (string $state) => __(CustomerNotifier::EVENTS[$state] ?? $state)),
                TextColumn::make('body')->label(__('Mətn'))->wrap()->limit(120)->tooltip(fn (CustomerMessage $m) => $m->body),
                TextColumn::make('status')->label(__('Status'))->badge()
                    ->formatStateUsing(fn (string $state) => __(CustomerMessage::STATUSES[$state] ?? $state))
                    ->color(fn (string $state) => match ($state) {
                        CustomerMessage::SENT => 'success', CustomerMessage::FAILED => 'danger', CustomerMessage::PENDING => 'warning', default => 'gray',
                    })
                    ->description(fn (CustomerMessage $m) => $m->last_error ? mb_substr($m->last_error, 0, 120) : $m->channel?->name),
            ])
            ->filters([
                SelectFilter::make('status')->label(__('Status'))->options(CustomerMessage::STATUSES),
                SelectFilter::make('event')->label(__('Hadisə'))->options(CustomerNotifier::EVENTS),
            ])
            ->recordActions([
                Action::make('resend')->label(__('Yenidən göndər'))->icon(Heroicon::OutlinedArrowPath)
                    ->visible(fn (CustomerMessage $record) => static::canPermission('manage')
                        && in_array($record->status, [CustomerMessage::FAILED, CustomerMessage::SKIPPED], true))
                    ->requiresConfirmation()->modalDescription(__('Müştərinin hazırkı telefon nömrəsi istifadə olunacaq.'))
                    ->action(function (CustomerMessage $record) {
                        $stop = $record->stop?->loadMissing(['customer', 'orders']);
                        $phone = Phone::international($stop?->orders->pluck('ship_to_phone')->filter()->first() ?? $record->customer?->phone);
                        if ($phone === null) {
                            Notification::make()->danger()->title(__('Müştərinin telefon nömrəsi düzgün deyil.'))->send();

                            return;
                        }
                        $record->update(['phone' => $phone, 'status' => CustomerMessage::PENDING, 'attempts' => 0, 'last_error' => null, 'next_attempt_at' => now()]);
                        SendCustomerMessage::dispatch($record->id, app(CurrentTenant::class)->id());
                        Notification::make()->success()->title(__('Mesaj növbəyə əlavə edildi'))->send();
                    }),
            ])
            ->defaultSort('id', 'desc');
    }

    public static function getPages(): array
    {
        return ['index' => ListCustomerMessages::route('/')];
    }
}
