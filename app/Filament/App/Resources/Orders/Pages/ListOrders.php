<?php

namespace App\Filament\App\Resources\Orders\Pages;

use App\Enums\OrderStatus;
use App\Filament\App\Resources\Orders\OrderResource;
use App\Models\Order;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;
use Filament\Schemas\Components\Tabs\Tab;
use Illuminate\Database\Eloquent\Builder;

class ListOrders extends ListRecords
{
    protected static string $resource = OrderResource::class;

    protected function getHeaderActions(): array
    {
        return [CreateAction::make()];
    }

    public function getTabs(): array
    {
        $tab = fn (string $label, OrderStatus ...$statuses) => Tab::make($label)
            ->modifyQueryUsing(fn (Builder $query) => $query->status(...$statuses))
            ->badge(fn () => Order::query()->status(...$statuses)->count() ?: null);

        return [
            'all' => Tab::make(__('Hamısı')),
            'pool' => $tab(__('Planlanmamış'), OrderStatus::New, OrderStatus::Failed),
            'active' => $tab(__('İcrada'), OrderStatus::Planned, OrderStatus::Picking, OrderStatus::Picked, OrderStatus::Loaded, OrderStatus::InTransit),
            'done' => $tab(__('Tamamlanmış'), OrderStatus::Delivered, OrderStatus::PartiallyDelivered, OrderStatus::Returned),
            'cancelled' => $tab(__('Ləğv'), OrderStatus::Cancelled),
        ];
    }
}
