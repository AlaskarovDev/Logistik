<?php

namespace App\Filament\App\Resources\Trips\Pages;

use App\Enums\StopStatus;
use App\Filament\App\Resources\Trips\TripResource;
use App\Models\Trip;
use Filament\Actions\EditAction;
use Filament\Infolists\Components\TextEntry;
use Filament\Infolists\Components\ViewEntry;
use Filament\Resources\Pages\ViewRecord;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;

class ViewTrip extends ViewRecord
{
    protected static string $resource = TripResource::class;

    protected function getHeaderActions(): array
    {
        return [...TripResource::lifecycleActions(), EditAction::make()];
    }

    public function infolist(Schema $schema): Schema
    {
        return $schema->columns(3)->components([
            Section::make()->columnSpan(1)->columns(2)->schema([
                TextEntry::make('status')->label(__('Status'))->badge(),
                TextEntry::make('planned_date')->label(__('Tarix'))->date('d.m.Y'),
                TextEntry::make('driver.name')->label(__('Sürücü'))->placeholder('—')
                    ->helperText(fn (Trip $r) => $r->driver?->phone),
                TextEntry::make('vehicle.plate')->label(__('Maşın'))->placeholder('—'),
                TextEntry::make('warehouse.name')->label(__('Anbar')),
                TextEntry::make('optimizer')->label(__('Optimallaşdırma'))->placeholder(__('əl ilə'))
                    ->formatStateUsing(fn ($state) => $state === 'vroom' ? 'VROOM (yol şəbəkəsi)' : __('evristik')),
                TextEntry::make('planned_start_at')->label(__('Başlanğıc'))->dateTime('H:i'),
                TextEntry::make('planned_end_at')->label(__('Qayıdış'))->dateTime('H:i'),
                TextEntry::make('planned_distance_m')->label(__('Məsafə'))->formatStateUsing(fn ($state) => number_format($state / 1000, 1).' km'),
                TextEntry::make('stops_count')->label(__('Dayanacaq / sifariş'))
                    ->formatStateUsing(fn ($state, Trip $r) => "{$state} / {$r->orders_count}"),
                TextEntry::make('total_weight_kg')->label(__('Yük (kq)'))
                    ->formatStateUsing(fn ($state, Trip $r) => number_format($state, 1).(($u = $r->weightUtilization()) !== null ? " · {$u}%" : ''))
                    ->color(fn (Trip $r) => ($r->weightUtilization() ?? 0) > 100 ? 'danger' : null),
                TextEntry::make('total_volume_m3')->label(__('Həcm (m³)'))
                    ->formatStateUsing(fn ($state, Trip $r) => number_format($state, 2).(($u = $r->volumeUtilization()) !== null ? " · {$u}%" : ''))
                    ->color(fn (Trip $r) => ($r->volumeUtilization() ?? 0) > 100 ? 'danger' : null),
                TextEntry::make('total_amount')->label(__('Məbləğ'))->numeric(2),
                TextEntry::make('cod_amount')->label(__('Toplanacaq (COD)'))->numeric(2),
                TextEntry::make('notes')->label(__('Qeyd'))->placeholder('—')->columnSpanFull(),
            ]),
            Section::make()->columnSpan(2)->schema([
                ViewEntry::make('map')->hiddenLabel()->view('filament.app.trip-map')
                    ->state(fn (Trip $record) => $this->mapData($record)),
            ]),
        ]);
    }

    private function mapData(Trip $trip): array
    {
        $trip->loadMissing(['warehouse', 'stops.customer', 'driver']);

        return [
            'depot' => $trip->warehouse?->hasLocation() ? [$trip->warehouse->lat, $trip->warehouse->lng] : null,
            'line' => $trip->route_geometry,
            'stops' => $trip->stops->filter(fn ($s) => $s->lat !== null)->map(fn ($s) => [
                'lat' => $s->lat,
                'lng' => $s->lng,
                'seq' => $s->sequence,
                'name' => $s->customer?->name,
                'status' => $s->status->getLabel(),
                'eta' => $s->planned_arrival_at?->format('H:i'),
                'color' => match ($s->status) {
                    StopStatus::Completed => '#16a34a',
                    StopStatus::Partial => '#d97706',
                    StopStatus::Failed => '#dc2626',
                    default => '#2563eb',
                },
            ])->values()->all(),
            'driver' => $trip->driver?->last_lat && $trip->driver->isOnline() ? [$trip->driver->last_lat, $trip->driver->last_lng] : null,
            'driverLabel' => $trip->driver?->name,
        ];
    }
}
