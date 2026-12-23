<?php

namespace App\Filament\App\Resources\Customers\Pages;

use App\Filament\App\Resources\Customers\CustomerResource;
use App\Models\Customer;
use App\Services\Portal\CustomerPortal;
use Filament\Actions\Action;
use Filament\Actions\DeleteAction;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\EditRecord;
use Filament\Support\Icons\Heroicon;

class EditCustomer extends EditRecord
{
    protected static string $resource = CustomerResource::class;

    protected function getHeaderActions(): array
    {
        return [
            Action::make('portal')->label(__('Müştəri portalı'))->icon(Heroicon::OutlinedLink)->color('gray')
                ->visible(fn (Customer $record) => CustomerResource::canPermission('update') && ! $record->trashed())
                ->modalHeading(__('Müştəri portalının linki'))
                ->modalDescription(__('Bu linki olan hər kəs müştərinin sifarişlərini görür və sifariş verə bilər. Yalnız müştərinin özünə göndərin.'))
                ->fillForm(fn (Customer $record) => ['url' => app(CustomerPortal::class)->url($record)])
                ->schema([
                    TextInput::make('url')->label(__('Link'))->readOnly()->copyable()->placeholder(__('hələ yaradılmayıb'))
                        ->helperText(fn (Customer $record) => $record->portal_last_seen_at ? __('Son giriş: :d', ['d' => $record->portal_last_seen_at->format('d.m.Y H:i')]) : null),
                ])
                ->modalSubmitActionLabel(fn (Customer $record) => $record->portal_token ? __('Linki dəyiş') : __('Link yarat'))
                ->extraModalFooterActions(fn (Customer $record) => $record->portal_token ? [
                    Action::make('revokePortal')->label(__('Linki söndür'))->color('danger')->requiresConfirmation()->cancelParentActions()
                        ->action(function (Customer $record) {
                            app(CustomerPortal::class)->revoke($record);
                            Notification::make()->success()->title(__('Link söndürüldü'))->send();
                        }),
                ] : [])
                ->action(function (Customer $record) {
                    $url = app(CustomerPortal::class)->issue($record);
                    Notification::make()->success()->title(__('Yeni link hazırdır'))->body($url)->persistent()->send();
                }),
            DeleteAction::make(),
        ];
    }
}
