<?php

namespace App\Filament\App\Resources\Orders\Pages;

use App\Filament\App\Resources\Orders\OrderResource;
use Filament\Actions\EditAction;
use Filament\Infolists\Components\RepeatableEntry;
use Filament\Infolists\Components\TextEntry;
use Filament\Resources\Pages\ViewRecord;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;

class ViewOrder extends ViewRecord
{
    protected static string $resource = OrderResource::class;

    protected function getHeaderActions(): array
    {
        return [EditAction::make(), ...OrderResource::lifecycleActions()];
    }

    public function infolist(Schema $schema): Schema
    {
        return $schema->components([
            Section::make()->columns(4)->schema([
                TextEntry::make('number')->label(__('Nömrə'))->weight('bold'),
                TextEntry::make('status')->label(__('Status'))->badge(),
                TextEntry::make('type')->label(__('Növ'))->badge()->color('gray'),
                TextEntry::make('source')->label(__('Mənbə'))
                    ->formatStateUsing(fn ($state, $record) => $record->external_id ? "{$state}: {$record->external_id}" : $state),
                TextEntry::make('customer.name')->label(__('Müştəri'))
                    ->formatStateUsing(fn ($state, $record) => "{$record->customer->code} — {$state}")->columnSpan(2),
                TextEntry::make('customer.address')->label(__('Ünvan'))->placeholder('—')->columnSpan(2),
                TextEntry::make('delivery_date')->label(__('Çatdırılma tarixi'))->date('d.m.Y'),
                TextEntry::make('window_from')->label(__('Vaxt aralığı'))->placeholder('—')
                    ->formatStateUsing(fn ($state, $record) => substr($state, 0, 5).' – '.substr((string) $record->window_to, 0, 5)),
                TextEntry::make('warehouse.name')->label(__('Anbar'))->placeholder('—'),
                TextEntry::make('zone.name')->label(__('Zona'))->placeholder('—'),
                TextEntry::make('payment_method')->label(__('Ödəniş'))->badge()->color('gray'),
                TextEntry::make('total_amount')->label(__('Məbləğ'))->numeric(2)->suffix(fn ($record) => ' '.$record->currency),
                TextEntry::make('cod_amount')->label(__('Toplanacaq (COD)'))->numeric(2),
                TextEntry::make('delivery_fee')->label(__('Çatdırılma haqqı'))->numeric(2)->placeholder(__('tarif yoxdur'))
                    ->visible(fn () => \Illuminate\Support\Facades\Gate::allows('costs.view'))
                    ->helperText(fn ($record) => $record->delivery_fee_manual ? __('əl ilə / ERP') : $record->tariff?->name),
                TextEntry::make('total_weight_kg')->label(__('Çəki / həcm'))
                    ->formatStateUsing(fn ($state, $record) => number_format($state, 1).' kq / '.number_format($record->total_volume_m3, 3).' m³'),
                TextEntry::make('failedReason.name')->label(__('Çatdırılmama səbəbi'))->color('danger')->visible(fn ($record) => $record->failed_reason_id),
                TextEntry::make('notes')->label(__('Qeyd'))->placeholder('—')->columnSpanFull(),
            ]),
            Section::make(__('Sətirlər'))->schema([
                RepeatableEntry::make('lines')->hiddenLabel()->table([
                    \Filament\Infolists\Components\RepeatableEntry\TableColumn::make(__('#')),
                    \Filament\Infolists\Components\RepeatableEntry\TableColumn::make(__('Məhsul')),
                    \Filament\Infolists\Components\RepeatableEntry\TableColumn::make(__('Miqdar')),
                    \Filament\Infolists\Components\RepeatableEntry\TableColumn::make(__('Qiymət')),
                    \Filament\Infolists\Components\RepeatableEntry\TableColumn::make(__('Məbləğ')),
                    \Filament\Infolists\Components\RepeatableEntry\TableColumn::make(__('Çatdırılıb')),
                ])->schema([
                    TextEntry::make('line_no'),
                    TextEntry::make('name')->formatStateUsing(fn ($state, $record) => trim("{$record->sku} {$state}")),
                    TextEntry::make('quantity')->formatStateUsing(fn ($state, $record) => rtrim(rtrim(number_format($state, 3, '.', ''), '0'), '.').' '.$record->unit),
                    TextEntry::make('unit_price')->numeric(2),
                    TextEntry::make('amount')->numeric(2),
                    TextEntry::make('delivered_qty')->placeholder('—'),
                ]),
            ]),
            Section::make(__('Çatdırılma sübutu'))
                ->visible(fn ($record) => $this->proofs($record)->isNotEmpty())
                ->schema([
                    \Filament\Infolists\Components\ViewEntry::make('pod')->hiddenLabel()->view('filament.app.order-pod')
                        ->state(fn ($record) => $this->proofs($record)),
                ]),
            Section::make(__('Status tarixçəsi'))->collapsible()->schema([
                RepeatableEntry::make('events')->hiddenLabel()->table([
                    \Filament\Infolists\Components\RepeatableEntry\TableColumn::make(__('Tarix')),
                    \Filament\Infolists\Components\RepeatableEntry\TableColumn::make(__('Status')),
                    \Filament\Infolists\Components\RepeatableEntry\TableColumn::make(__('Kanal')),
                    \Filament\Infolists\Components\RepeatableEntry\TableColumn::make(__('İstifadəçi')),
                    \Filament\Infolists\Components\RepeatableEntry\TableColumn::make(__('Səbəb / qeyd')),
                ])->schema([
                    TextEntry::make('created_at')->dateTime('d.m.Y H:i'),
                    TextEntry::make('to_status')->badge(),
                    TextEntry::make('channel'),
                    TextEntry::make('user.name')->placeholder(__('Sistem')),
                    TextEntry::make('note')->formatStateUsing(fn ($state, $record) => trim(($record->reason?->name ?? '').' '.$state))->placeholder('—'),
                ]),
            ]),
        ]);
    }

    private ?\Illuminate\Support\Collection $proofCache = null;

    /** Proofs of every delivery attempt of this order (incl. earlier trips). */
    private function proofs($record): \Illuminate\Support\Collection
    {
        return $this->proofCache ??= \App\Models\ProofOfDelivery::query()->with(['driver', 'stop.trip'])
            ->whereJsonContains('order_ids', $record->id)->orderByDesc('occurred_at')->get();
    }

    protected function resolveRecord(int|string $key): \Illuminate\Database\Eloquent\Model
    {
        return parent::resolveRecord($key)->load(['customer', 'warehouse', 'zone', 'lines', 'events.user', 'events.reason', 'failedReason', 'tariff']);
    }
}
