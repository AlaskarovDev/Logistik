<?php

namespace App\Filament\App\Resources\Tariffs\Pages;

use App\Filament\App\Resources\Tariffs\TariffResource;
use App\Services\Costs\TariffService;
use Filament\Actions\Action;
use Filament\Actions\CreateAction;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ListRecords;
use Filament\Support\Icons\Heroicon;

class ListTariffs extends ListRecords
{
    protected static string $resource = TariffResource::class;

    protected function getHeaderActions(): array
    {
        return [
            Action::make('reapply')->label(__('Açıq sifarişlərə tətbiq et'))->icon(Heroicon::OutlinedArrowPath)->color('gray')
                ->visible(fn () => TariffResource::canPermission('manage'))
                ->requiresConfirmation()
                ->modalDescription(__('Yola çıxmamış sifarişlərin çatdırılma haqqı yenidən hesablanacaq. Əl ilə yazılan haqqa toxunulmur.'))
                ->action(function () {
                    $n = app(TariffService::class)->reapplyToOpenOrders();
                    Notification::make()->success()->title(__(':n sifariş yeniləndi', ['n' => $n]))->send();
                }),
            CreateAction::make(),
        ];
    }
}
