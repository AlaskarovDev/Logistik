<?php

namespace App\Filament\App\Widgets;

use App\Enums\TripStatus;
use App\Filament\App\Resources\Trips\TripResource;
use App\Models\Trip;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Filament\Widgets\TableWidget;
use Illuminate\Support\Facades\Gate;

class ActiveTripsTable extends TableWidget
{
    protected static ?int $sort = 4;

    protected int|string|array $columnSpan = 'full';

    public static function canView(): bool
    {
        return Gate::allows('trips.view');
    }

    public function table(Table $table): Table
    {
        return $table
            ->heading(__('Bu günün reysləri'))
            ->query(fn () => Trip::query()->with(['driver', 'vehicle', 'stops'])
                ->whereDate('planned_date', today()->toDateString())
                ->whereNot('status', TripStatus::Cancelled->value))
            ->columns([
                TextColumn::make('number')->label(__('Reys'))->weight('bold'),
                TextColumn::make('status')->label(__('Status'))->badge(),
                TextColumn::make('driver.name')->label(__('Sürücü'))->placeholder('—'),
                TextColumn::make('vehicle.plate')->label(__('Maşın'))->placeholder('—'),
                TextColumn::make('progress')->label(__('İcra'))
                    ->getStateUsing(fn (Trip $record) => $record->stops->filter(fn ($s) => $s->status->isDone())->count().' / '.$record->stops_count),
                TextColumn::make('next')->label(__('Növbəti dayanacaq'))
                    ->getStateUsing(function (Trip $record) {
                        $next = $record->stops->first(fn ($s) => ! $s->status->isDone());

                        return $next ? '#'.$next->sequence.' · '.(($next->eta_at ?? $next->planned_arrival_at)?->format('H:i') ?? '—') : '—';
                    }),
            ])
            ->recordUrl(fn (Trip $record) => TripResource::getUrl('view', ['record' => $record]))
            ->defaultSort('number')
            ->paginated([10, 25]);
    }
}
