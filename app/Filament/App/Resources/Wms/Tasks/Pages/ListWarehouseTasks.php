<?php

namespace App\Filament\App\Resources\Wms\Tasks\Pages;

use App\Filament\App\Resources\Wms\Tasks\WarehouseTaskResource;
use App\Services\Wms\ReplenishmentService;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ListRecords;
use Filament\Schemas\Components\Tabs\Tab;
use Filament\Support\Icons\Heroicon;
use Illuminate\Database\Eloquent\Builder;

class ListWarehouseTasks extends ListRecords
{
    protected static string $resource = WarehouseTaskResource::class;

    protected function getHeaderActions(): array
    {
        return [
            Action::make('replenish')->label(__('Doldurma tapşırıqları yarat'))->icon(Heroicon::OutlinedArrowPathRoundedSquare)->color('gray')
                ->visible(fn () => WarehouseTaskResource::canPermission('manage'))
                ->action(fn () => Notification::make()->success()
                    ->title(__(':n doldurma tapşırığı yaradıldı', ['n' => app(ReplenishmentService::class)->run()]))->send()),
        ];
    }

    public function getTabs(): array
    {
        return [
            'open' => Tab::make(__('Açıq'))->modifyQueryUsing(fn (Builder $query) => $query->whereIn('status', ['open', 'in_progress'])),
            'all' => Tab::make(__('Hamısı')),
        ];
    }
}
