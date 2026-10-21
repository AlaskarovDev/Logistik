<?php

namespace App\Filament\App\Resources\Webhooks\RelationManagers;

use App\Jobs\DeliverWebhook;
use App\Models\WebhookDelivery;
use App\Support\Tenancy\CurrentTenant;
use Filament\Actions\Action;
use Filament\Infolists\Components\CodeEntry;
use Filament\Infolists\Components\TextEntry;
use Filament\Notifications\Notification;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Support\Facades\Gate;

class DeliveriesRelationManager extends RelationManager
{
    protected static string $relationship = 'deliveries';

    protected static ?string $title = 'Göndərişlər';

    public function isReadOnly(): bool
    {
        return true;
    }

    public function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('created_at')->label(__('Tarix'))->dateTime('d.m.Y H:i:s'),
                TextColumn::make('event')->label(__('Hadisə'))->badge()->color('gray'),
                TextColumn::make('status')->label(__('Status'))->badge()->color(fn (string $state) => match ($state) {
                    'success' => 'success', 'failed' => 'danger', default => 'warning',
                }),
                TextColumn::make('attempts')->label(__('Cəhd')),
                TextColumn::make('response_status')->label('HTTP'),
                TextColumn::make('last_error')->label(__('Xəta'))->limit(60)->placeholder('—'),
                TextColumn::make('next_attempt_at')->label(__('Növbəti cəhd'))->since()->placeholder('—'),
            ])
            ->filters([
                SelectFilter::make('status')->options(['pending' => 'pending', 'success' => 'success', 'failed' => 'failed']),
            ])
            ->recordActions([
                Action::make('payload')->label(__('Bax'))->icon(Heroicon::OutlinedEye)
                    ->schema([
                        TextEntry::make('event_id')->label('Event ID'),
                        CodeEntry::make('payload')->label('Payload')
                            ->state(fn (WebhookDelivery $record) => json_encode($record->payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE)),
                        TextEntry::make('response_body')->label(__('Cavab'))->placeholder('—'),
                    ])
                    ->modalSubmitAction(false),
                Action::make('retry')->label(__('Yenidən göndər'))->icon(Heroicon::OutlinedArrowPath)
                    ->visible(fn (WebhookDelivery $record) => $record->status !== 'success' && Gate::allows('integrations.manage'))
                    ->action(function (WebhookDelivery $record) {
                        $record->update(['status' => 'pending', 'attempts' => 0, 'next_attempt_at' => now()]);
                        DeliverWebhook::dispatch($record->id, app(CurrentTenant::class)->id());
                        Notification::make()->success()->title(__('Növbəyə əlavə edildi'))->send();
                    }),
            ])
            ->defaultSort('id', 'desc');
    }
}
