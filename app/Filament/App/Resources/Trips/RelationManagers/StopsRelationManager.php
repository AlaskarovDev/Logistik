<?php

namespace App\Filament\App\Resources\Trips\RelationManagers;

use App\Filament\App\Resources\Orders\OrderResource;
use App\Filament\App\Resources\Trips\TripResource;
use App\Models\TripStop;
use App\Services\Routing\PlanningService;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Gate;

class StopsRelationManager extends RelationManager
{
    protected static string $relationship = 'stops';

    public static function getTitle(Model $ownerRecord, string $pageClass): string
    {
        return __('Dayanacaqlar');
    }

    public function isReadOnly(): bool
    {
        return true;
    }

    public static function canViewForRecord(Model $ownerRecord, string $pageClass): bool
    {
        return Gate::allows('trips.view');
    }

    private function editable(): bool
    {
        return $this->getOwnerRecord()->status->isEditable() && Gate::allows('trips.plan');
    }

    protected function canReorder(): bool
    {
        return $this->editable();
    }

    /** Drag & drop re-sequencing goes through the planner (ETAs, km, geometry). */
    public function reorderTable(array $order, int|string|null $draggedRecordKey = null): void
    {
        if (! $this->editable()) {
            return;
        }
        app(PlanningService::class)->reorder($this->getOwnerRecord(), array_map('intval', $order));
        $this->flushCachedTableRecords();
    }

    public function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query) => $query->with(['customer', 'orders']))
            ->columns([
                TextColumn::make('sequence')->label('#')->weight('bold'),
                TextColumn::make('customer.name')->label(__('Müştəri'))->wrap()
                    ->description(fn (TripStop $s) => $s->customer?->address),
                TextColumn::make('orders')->label(__('Sifarişlər'))
                    ->getStateUsing(fn (TripStop $s) => $s->orders->map(fn ($o) => $o->number)->all())
                    ->badge()->color('gray')
                    ->url(fn (TripStop $s) => $s->orders->count() === 1 ? OrderResource::getUrl('view', ['record' => $s->orders->first()]) : null),
                TextColumn::make('weight')->label(__('Yük'))
                    ->getStateUsing(fn (TripStop $s) => number_format($s->orders->sum('total_weight_kg'), 1).' kq'),
                TextColumn::make('window_from')->label(__('Qəbul saatı'))->placeholder('—')
                    ->formatStateUsing(fn ($state, TripStop $s) => substr($state, 0, 5).'–'.substr((string) $s->window_to, 0, 5)),
                TextColumn::make('planned_arrival_at')->label(__('Plan'))->dateTime('H:i'),
                TextColumn::make('arrived_at')->label(__('Fakt'))->dateTime('H:i')->placeholder('—')
                    ->description(fn (TripStop $s) => $s->arrival_distance_m !== null ? $s->arrival_distance_m.' m' : null),
                TextColumn::make('distance_from_prev_m')->label(__('Məsafə'))
                    ->formatStateUsing(fn ($state) => number_format($state / 1000, 1).' km'),
                TextColumn::make('status')->label(__('Status'))->badge(),
            ])
            ->recordActions([
                ActionGroup::make([
                    Action::make('trackingLink')->label(__('İzləmə linki'))->icon(Heroicon::OutlinedLink)
                        ->visible(fn (TripStop $record) => filled($record->tracking_token))
                        ->modalHeading(__('Müştəri üçün izləmə linki'))
                        ->modalDescription(fn (TripStop $record) => route('track', $record->tracking_token))
                        ->modalSubmitAction(false)
                        ->modalCancelActionLabel(__('Bağla')),
                    Action::make('up')->label(__('Yuxarı'))->icon(Heroicon::OutlinedArrowUp)
                        ->visible(fn (TripStop $s) => $this->editable() && $s->sequence > 1)
                        ->action(fn (TripStop $s) => $this->move($s, -1)),
                    Action::make('down')->label(__('Aşağı'))->icon(Heroicon::OutlinedArrowDown)
                        ->visible(fn (TripStop $s) => $this->editable() && $s->sequence < $this->getOwnerRecord()->stops_count)
                        ->action(fn (TripStop $s) => $this->move($s, 1)),
                    Action::make('remove')->label(__('Reysdən çıxar'))->icon(Heroicon::OutlinedMinusCircle)->color('danger')
                        ->visible(fn () => $this->editable())
                        ->requiresConfirmation()
                        ->action(fn (TripStop $s) => TripResource::run(__('Dayanacaq çıxarıldı'), function (PlanningService $p) use ($s) {
                            foreach ($s->orders as $order) {
                                $p->removeOrder($order, __('dayanacaq çıxarıldı'));
                            }
                        })),
                ]),
            ])
            ->defaultSort('sequence')
            ->reorderable('sequence', $this->editable())
            ->reorderRecordsTriggerAction(fn (Action $action, bool $isReordering) => $action
                ->label($isReordering ? __('Bitir') : __('Sıranı dəyiş (sürüklə)'))->button())
            ->paginated(false);
    }

    private function move(TripStop $stop, int $direction): void
    {
        $ids = $this->getOwnerRecord()->stops()->pluck('id')->all();
        $i = array_search($stop->id, $ids, true);
        $j = $i + $direction;
        if ($i === false || ! isset($ids[$j])) {
            return;
        }
        [$ids[$i], $ids[$j]] = [$ids[$j], $ids[$i]];

        app(PlanningService::class)->reorder($this->getOwnerRecord(), $ids);
    }
}
