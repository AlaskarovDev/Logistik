<?php

namespace App\Filament\App\Resources\Trips\Pages;

use App\Enums\TripStatus;
use App\Filament\App\Pages\GroupBuilder;
use App\Filament\App\Pages\PlanningBoard;
use App\Filament\App\Resources\Trips\TripResource;
use App\Models\Trip;
use Filament\Actions\Action;
use Filament\Resources\Pages\ListRecords;
use Filament\Schemas\Components\Tabs\Tab;
use Filament\Support\Icons\Heroicon;
use Illuminate\Database\Eloquent\Builder;

class ListTrips extends ListRecords
{
    protected static string $resource = TripResource::class;

    public function getSubheading(): ?string
    {
        return __('Qrup yaratma, idarəetmə və göndərmə');
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('plan')->label(__('Planlama lövhəsi'))->icon(Heroicon::OutlinedMap)->color('gray')
                ->url(PlanningBoard::getUrl())->visible(fn () => PlanningBoard::canAccess()),
            Action::make('group')->label(__('Yükləmə əməliyyatı'))->icon(Heroicon::OutlinedPlus)
                ->url(GroupBuilder::getUrl())->visible(fn () => GroupBuilder::canAccess()),
        ];
    }

    /** Status / print tabs with live counters (the legacy stat cards). */
    public function getTabs(): array
    {
        $counts = Trip::query()->toBase()
            ->selectRaw('status, count(*) as total, sum(case when print_count > 0 then 1 else 0 end) as printed')
            ->groupBy('status')->get()->keyBy('status');
        $count = fn (TripStatus ...$statuses) => (int) collect($statuses)->sum(fn ($s) => $counts->get($s->value)?->total ?? 0);
        $printed = (int) $counts->sum('printed');
        $awaiting = (int) ($counts->get(TripStatus::Ready->value)?->total ?? 0) - (int) ($counts->get(TripStatus::Ready->value)?->printed ?? 0);

        return [
            'all' => Tab::make(__('Hamısı'))->badge($counts->sum('total')),
            'draft' => Tab::make(__('Qaralama'))->badge($count(TripStatus::Draft))->badgeColor('gray')
                ->modifyQueryUsing(fn (Builder $query) => $query->where('status', TripStatus::Draft->value)),
            'ready' => Tab::make(__('Hazır'))->badge($count(TripStatus::Ready))->badgeColor('info')
                ->modifyQueryUsing(fn (Builder $query) => $query->where('status', TripStatus::Ready->value)),
            'awaiting_print' => Tab::make(__('Çap gözləyir'))->badge($awaiting)->badgeColor('warning')
                ->modifyQueryUsing(fn (Builder $query) => $query->where('status', TripStatus::Ready->value)->where('print_count', 0)),
            'printed' => Tab::make(__('Çap edilmiş'))->badge($printed)->badgeColor('info')
                ->modifyQueryUsing(fn (Builder $query) => $query->where('print_count', '>', 0)),
            'in_progress' => Tab::make(__('Göndərilib (yolda)'))->badge($count(TripStatus::InProgress))->badgeColor('warning')
                ->modifyQueryUsing(fn (Builder $query) => $query->where('status', TripStatus::InProgress->value)),
            'completed' => Tab::make(__('Tamamlanıb'))->badge($count(TripStatus::Completed))->badgeColor('success')
                ->modifyQueryUsing(fn (Builder $query) => $query->where('status', TripStatus::Completed->value)),
            'today' => Tab::make(__('Bu gün'))
                ->modifyQueryUsing(fn (Builder $query) => $query->whereDate('planned_date', today())),
        ];
    }

    public function getDefaultActiveTab(): string|int|null
    {
        return 'all';
    }
}
