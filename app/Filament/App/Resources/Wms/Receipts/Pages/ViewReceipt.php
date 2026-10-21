<?php

namespace App\Filament\App\Resources\Wms\Receipts\Pages;

use App\Filament\App\Resources\Wms\Receipts\ReceiptResource;
use App\Models\Wms\Receipt;
use App\Services\Wms\ReceivingService;
use Filament\Actions\Action;
use Filament\Actions\EditAction;
use Filament\Infolists\Components\TextEntry;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ViewRecord;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;

class ViewReceipt extends ViewRecord
{
    protected static string $resource = ReceiptResource::class;

    protected function getHeaderActions(): array
    {
        return [
            Action::make('close')->label(__('Qəbulu bağla'))->icon(Heroicon::OutlinedCheckCircle)->color('success')
                ->visible(fn (Receipt $record) => $record->isOpen() && ReceiptResource::canPermission('receive'))
                ->requiresConfirmation()
                ->modalDescription(__('Qəbul edilmiş miqdarlar üçün yerləşdirmə tapşırıqları yaradılacaq və ERP-yə bildiriş göndəriləcək.'))
                ->action(function (Receipt $record) {
                    app(ReceivingService::class)->close($record, auth()->id());
                    Notification::make()->success()->title(__('Qəbul bağlandı, yerləşdirmə tapşırıqları yaradıldı'))->send();
                    $this->record->refresh();
                }),
            Action::make('cancel')->label(__('Ləğv et'))->icon(Heroicon::OutlinedXCircle)->color('danger')
                ->visible(fn (Receipt $record) => $record->status === 'expected' && ReceiptResource::canPermission('update'))
                ->requiresConfirmation()
                ->action(function (Receipt $record) {
                    $record->forceFill(['status' => 'cancelled'])->save();
                    Notification::make()->success()->title(__('Qəbul ləğv edildi'))->send();
                }),
            EditAction::make(),
        ];
    }

    public function infolist(Schema $schema): Schema
    {
        return $schema->components([
            Section::make()->columns(4)->schema([
                TextEntry::make('number')->label(__('Nömrə'))->weight('bold'),
                TextEntry::make('status')->label(__('Status'))->badge()
                    ->color(fn (string $state) => ReceiptResource::statusColor($state))
                    ->formatStateUsing(fn (string $state) => ReceiptResource::statusOptions()[$state] ?? $state),
                TextEntry::make('warehouse.name')->label(__('Anbar')),
                TextEntry::make('expected_at')->label(__('Gözlənilən tarix'))->date('d.m.Y')->placeholder('—'),
                TextEntry::make('supplier_name')->label(__('Təchizatçı'))->placeholder('—'),
                TextEntry::make('supplier_document')->label(__('Təchizatçı sənədi'))->placeholder('—'),
                TextEntry::make('source')->label(__('Mənbə'))
                    ->formatStateUsing(fn ($state, Receipt $record) => $record->external_id ? "{$state}: {$record->external_id}" : $state),
                TextEntry::make('received_at')->label(__('Qəbul edilib'))->dateTime('d.m.Y H:i')->placeholder('—'),
                TextEntry::make('notes')->label(__('Qeyd'))->placeholder('—')->columnSpanFull(),
            ])->columnSpanFull(),
        ]);
    }
}
