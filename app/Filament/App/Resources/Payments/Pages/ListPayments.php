<?php

namespace App\Filament\App\Resources\Payments\Pages;

use App\Filament\App\Resources\Payments\PaymentResource;
use App\Models\Driver;
use App\Services\Delivery\CashHandoverService;
use App\Services\Delivery\DeliveryException;
use Filament\Actions\Action;
use Filament\Infolists\Components\TextEntry;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ListRecords;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Support\Icons\Heroicon;

class ListPayments extends ListRecords
{
    protected static string $resource = PaymentResource::class;

    protected function getHeaderActions(): array
    {
        return [
            Action::make('handover')->label(__('Kassa təhvili'))->icon(Heroicon::OutlinedInboxArrowDown)
                ->visible(fn () => PaymentResource::canPermission('reconcile'))
                ->schema([
                    Select::make('driver_id')->label(__('Sürücü'))->required()->live()
                        ->options(fn () => Driver::query()->orderBy('name')->pluck('name', 'id')),
                    TextEntry::make('expected')->label(__('Sürücüdə olan nağd'))
                        ->state(fn (Get $get) => ($d = Driver::find($get('driver_id')))
                            ? number_format(app(CashHandoverService::class)->outstanding($d), 2).' AZN' : '—'),
                    TextInput::make('received')->label(__('Qəbul edilən məbləğ'))->numeric()->required()->minValue(0),
                    Textarea::make('note')->label(__('Qeyd'))->rows(2),
                ])
                ->action(function (array $data) {
                    try {
                        $handover = app(CashHandoverService::class)->handover(Driver::findOrFail($data['driver_id']), (float) $data['received'], $data['note'] ?? null, auth()->id());
                    } catch (DeliveryException $e) {
                        Notification::make()->danger()->title($e->getMessage())->send();

                        return;
                    }

                    $diff = round((float) $handover->received_amount - (float) $handover->expected_amount, 2);
                    Notification::make()
                        ->title(__('Təhvil qeydə alındı'))
                        ->body($diff == 0.0 ? __('Fərq yoxdur.') : __('Fərq: :d AZN', ['d' => number_format($diff, 2)]))
                        ->{$diff == 0.0 ? 'success' : 'warning'}()
                        ->send();
                }),
        ];
    }
}
