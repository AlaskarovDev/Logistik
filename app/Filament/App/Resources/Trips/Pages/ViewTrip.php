<?php

namespace App\Filament\App\Resources\Trips\Pages;

use App\Enums\StopStatus;
use App\Filament\App\Pages\LoadPlanBoard;
use App\Filament\App\Resources\Trips\TripResource;
use App\Models\Trip;
use App\Services\Costs\TripEconomics;
use App\Services\Routing\PlanningService;
use Filament\Actions\Action;
use Filament\Actions\EditAction;
use Filament\Infolists\Components\TextEntry;
use Filament\Infolists\Components\ViewEntry;
use Filament\Resources\Pages\ViewRecord;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\On;

class ViewTrip extends ViewRecord
{
    protected static string $resource = TripResource::class;

    protected function getHeaderActions(): array
    {
        return [
            Action::make('loadPlan')->label(__('Yükləmə planı'))->icon('heroicon-o-cube')->color('gray')
                ->url(fn (Trip $record) => LoadPlanBoard::getUrl(['trip' => $record->id]))
                ->visible(fn () => LoadPlanBoard::canAccess()),
            ...TripResource::lifecycleActions(),
            EditAction::make(),
        ];
    }

    public function infolist(Schema $schema): Schema
    {
        return $schema->columns(3)->components([
            Section::make(__('Diqqət'))->icon('heroicon-o-exclamation-triangle')->iconColor('warning')->columnSpanFull()
                ->visible(fn (Trip $record) => $record->status->isEditable() && $this->attention($record) !== [])
                ->schema([
                    TextEntry::make('attention')->hiddenLabel()->listWithLineBreaks()->bulleted()
                        ->getStateUsing(fn (Trip $record) => $this->attention($record)),
                ]),
            Section::make()->columnSpan(1)->columns(2)->schema([
                TextEntry::make('status')->label(__('Status'))->badge(),
                TextEntry::make('planned_date')->label(__('Tarix / reys №'))
                    ->formatStateUsing(fn ($state, Trip $r) => $r->planned_date->format('d.m.Y').' · '.__('reys :n', ['n' => $r->reys_no])),
                TextEntry::make('region.name')->label(__('Region'))->placeholder('—'),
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
                    ->formatStateUsing(fn ($state, Trip $r) => "{$state} / {$r->orders_count}".($r->returns_count ? ' · '.__(':n qaytarma', ['n' => $r->returns_count]) : '')),
                TextEntry::make('total_boxes')->label(__('Qutu'))->numeric(0),
                TextEntry::make('fuel')->label(__('Yanacaq (təxmini)'))
                    ->getStateUsing(fn (Trip $r) => $r->fuelEstimate())
                    ->formatStateUsing(fn ($state, Trip $r) => "{$state} l · {$r->vehicle?->fuel_norm_l100} l/100km")
                    ->placeholder(__('maşının normu yoxdur')),
                TextEntry::make('total_weight_kg')->label(__('Yük (kq)'))
                    ->formatStateUsing(fn ($state, Trip $r) => number_format($state, 1).(($u = $r->weightUtilization()) !== null ? " · {$u}%" : ''))
                    ->color(fn (Trip $r) => ($r->weightUtilization() ?? 0) > 100 ? 'danger' : null),
                TextEntry::make('total_volume_m3')->label(__('Həcm (m³)'))
                    ->formatStateUsing(fn ($state, Trip $r) => number_format($state, 2).(($u = $r->volumeUtilization()) !== null ? " · {$u}%" : ''))
                    ->color(fn (Trip $r) => ($r->volumeUtilization() ?? 0) > 100 ? 'danger' : null),
                TextEntry::make('total_amount')->label(__('Məbləğ'))->numeric(2),
                TextEntry::make('cod_amount')->label(__('Toplanacaq (COD)'))->numeric(2),
                TextEntry::make('temperature')->label(__('Temperatur'))
                    ->getStateUsing(fn (Trip $r) => $this->temperature($r))->visible(fn (Trip $r) => $this->temperature($r) !== null)
                    ->color(fn (Trip $r) => $r->vehicle?->temperatureOutOfRange() && $r->status === \App\Enums\TripStatus::InProgress ? 'danger' : null),
                TextEntry::make('notes')->label(__('Qeyd'))->placeholder('—')->columnSpanFull(),
                TextEntry::make('navigation')->label(__('Naviqasiya'))->columnSpanFull()
                    ->getStateUsing(fn (Trip $r) => $this->navigationLinks($r))
                    ->html()
                    ->placeholder('—'),
            ]),
            Section::make()->columnSpan(2)->schema([
                ViewEntry::make('map')->hiddenLabel()->view('filament.app.trip-map')
                    ->state(fn (Trip $record) => $this->mapData($record)),
            ]),
            Section::make(__('Xərc və mənfəət'))->icon('heroicon-o-calculator')->columnSpanFull()->columns(5)->collapsible()
                ->visible(fn () => Gate::allows('costs.view'))
                ->description(fn (Trip $record) => $this->money($record)['estimate'] ? __('Plan üzrə təxmin; reys bağlananda dəqiqləşir.') : null)
                ->schema([
                    TextEntry::make('cost_fuel')->label(__('Yanacaq'))->getStateUsing(fn (Trip $r) => $this->money($r)['fuel'])->numeric(2)
                        ->helperText(fn (Trip $r) => ($e = $this->money($r))['fuel_l'] !== null ? "{$e['fuel_l']} l × ".($e['fuel_price'] ?? '?') : null),
                    TextEntry::make('cost_vehicle')->label(__('Maşın'))->getStateUsing(fn (Trip $r) => $this->money($r)['vehicle'])->numeric(2)
                        ->helperText(fn (Trip $r) => $this->money($r)['km'].' km'.($this->money($r)['km_actual'] ? ' ('.__('speedometr').')' : '')),
                    TextEntry::make('cost_driver')->label(__('Sürücü'))->getStateUsing(fn (Trip $r) => $this->money($r)['driver'])->numeric(2),
                    TextEntry::make('cost_extra')->label(__('Əlavə xərclər'))->getStateUsing(fn (Trip $r) => $this->money($r)['expenses'])->numeric(2),
                    TextEntry::make('cost_total')->label(__('Cəmi xərc'))->getStateUsing(fn (Trip $r) => $this->money($r)['total'])->numeric(2)->weight('bold'),
                    TextEntry::make('cost_fees')->label(__('Çatdırılma haqqı'))->getStateUsing(fn (Trip $r) => $this->money($r)['fees'])->numeric(2),
                    TextEntry::make('cost_profit')->label(__('Mənfəət'))->getStateUsing(fn (Trip $r) => $this->money($r)['profit'])->numeric(2)->weight('bold')
                        ->color(fn (Trip $r) => $this->money($r)['profit'] < 0 ? 'danger' : 'success'),
                    TextEntry::make('cost_stop')->label(__('1 dayanacaq'))->getStateUsing(fn (Trip $r) => $this->money($r)['per_stop'])->numeric(2)->placeholder('—'),
                    TextEntry::make('cost_pct')->label(__('Malın dəyərinə görə xərc'))->getStateUsing(fn (Trip $r) => $this->money($r)['pct_of_goods'])->suffix('%')->placeholder('—'),
                    TextEntry::make('cost_missing')->label(__('Hesaba daxil deyil'))->getStateUsing(fn (Trip $r) => implode(', ', $this->money($r)['missing']) ?: null)
                        ->placeholder('—')->color('warning'),
                ]),
        ]);
    }

    /** Lowest and highest cargo temperature during the trip, for the customer's quality claim. */
    private function temperature(Trip $trip): ?string
    {
        return $this->temperature[$trip->id] ??= (function () use ($trip) {
            $t = $trip->positions()->whereNotNull('temp_c')->selectRaw('min(temp_c) as low, max(temp_c) as high')->toBase()->first();

            return $t?->low === null ? '' : round($t->low, 1).' … '.round($t->high, 1).' °C';
        })() ?: null;
    }

    /** @var array<int, string> */
    private array $temperature = [];

    private ?array $money = null;

    /** @return array<string, mixed> */
    private function money(Trip $trip): array
    {
        return $this->money ??= app(TripEconomics::class)->for($trip);
    }

    /** The expenses tab changed something: recalculate. */
    #[On('trip-expenses-changed')]
    public function refreshCosts(): void
    {
        $this->money = null;
        $this->record->unsetRelation('expenses');
    }

    private ?array $attention = null;

    /** Why the trip cannot be dispatched yet, and softer warnings. @return list<string> */
    private function attention(Trip $trip): array
    {
        $planning = app(PlanningService::class);

        return $this->attention ??= [...$planning->readinessIssues($trip), ...$planning->readinessWarnings($trip)];
    }

    /** Google Maps (multi-stop) and Waze (first open stop) deep links. */
    private function navigationLinks(Trip $trip): ?string
    {
        $trip->loadMissing(['warehouse', 'stops']);
        $stops = $trip->stops->filter(fn ($s) => $s->lat !== null)->values();
        if ($stops->isEmpty()) {
            return null;
        }
        $point = fn ($s) => $s->lat.','.$s->lng;
        $origin = $trip->warehouse?->hasLocation() ? $trip->warehouse->lat.','.$trip->warehouse->lng : $point($stops->first());
        // Google accepts up to ~9 waypoints in a URL; the rest are left to the driver app.
        $google = 'https://www.google.com/maps/dir/?api=1&travelmode=driving&origin='.$origin
            .'&destination='.$point($stops->take(10)->last())
            .'&waypoints='.$stops->take(9)->map($point)->implode('|');
        $next = $stops->first(fn ($s) => ! $s->status->isDone()) ?? $stops->first();
        $waze = 'https://waze.com/ul?ll='.$point($next).'&navigate=yes';

        return '<a href="'.e($google).'" target="_blank" rel="noopener" style="color:#2563eb;text-decoration:underline">Google Maps</a>'
            .' &nbsp;·&nbsp; <a href="'.e($waze).'" target="_blank" rel="noopener" style="color:#2563eb;text-decoration:underline">Waze</a>';
    }

    private function mapData(Trip $trip): array
    {
        $trip->loadMissing(['warehouse', 'stops.customer', 'driver', 'vehicle']);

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
            'driver' => ($p = $trip->livePosition()) && $p['seen_at']->gt(now()->subMinutes(10)) ? [$p['lat'], $p['lng']] : null,
            'driverLabel' => $trip->driver?->name,
        ];
    }
}
