<?php

namespace App\Filament\App\Resources\Trips\Pages;

use App\Enums\TripStatus;
use App\Filament\App\Pages\PlanningBoard;
use App\Filament\App\Resources\Trips\TripResource;
use Filament\Actions\Action;
use Filament\Resources\Pages\ListRecords;
use Filament\Schemas\Components\Tabs\Tab;
use Filament\Support\Icons\Heroicon;
use Illuminate\Database\Eloquent\Builder;

class ListTrips extends ListRecords
{
    protected static string $resource = TripResource::class;

    protected function getHeaderActions(): array
    {
        return [
            Action::make('plan')->label(__('Planlama lövhəsi'))->icon(Heroicon::OutlinedMap)
                ->url(PlanningBoard::getUrl())->visible(fn () => PlanningBoard::canAccess()),
        ];
    }

    public function getTabs(): array
    {
        return [
            'today' => Tab::make(__('Bu gün'))->modifyQueryUsing(fn (Builder $query) => $query->whereDate('planned_date', today())),
            'upcoming' => Tab::make(__('Gələcək'))->modifyQueryUsing(fn (Builder $query) => $query->whereDate('planned_date', '>', today())),
            'active' => Tab::make(__('Aktiv'))->modifyQueryUsing(fn (Builder $query) => $query->whereIn('status', [TripStatus::Ready->value, TripStatus::InProgress->value])),
            'all' => Tab::make(__('Hamısı')),
        ];
    }

    public function getDefaultActiveTab(): string|int|null
    {
        return 'all';
    }
}
