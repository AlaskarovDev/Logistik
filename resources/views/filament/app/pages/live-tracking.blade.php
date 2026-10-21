<x-filament-panels::page>
    @php $trips = $this->activeTrips(); @endphp
    <div wire:poll.20s="refresh"></div>

    <x-filament::section style="padding:0">
        <div wire:ignore x-data="qslLiveMap(@js($this->mapData()))" style="height:600px;border-radius:12px;overflow:hidden">
            <div x-ref="map" style="height:100%;width:100%"></div>
        </div>
    </x-filament::section>

    <x-filament::section>
        <x-slot name="heading">{{ __('Aktiv reyslər') }} ({{ $trips->count() }})</x-slot>
        <div style="display:grid;grid-template-columns:repeat(auto-fill,minmax(260px,1fr));gap:12px">
            @forelse ($trips as $trip)
                @php
                    $done = $trip->stops->filter(fn ($s) => $s->status->isDone())->count();
                    $pct = $trip->stops_count ? round($done / $trip->stops_count * 100) : 0;
                    $next = $trip->stops->first(fn ($s) => ! $s->status->isDone());
                @endphp
                <a href="{{ \App\Filament\App\Resources\Trips\TripResource::getUrl('view', ['record' => $trip]) }}"
                   style="display:block;border:1px solid rgba(127,127,127,.25);border-radius:10px;padding:10px">
                    <div style="display:flex;justify-content:space-between;align-items:center">
                        <b>{{ $trip->number }}</b>
                        <x-filament::badge :color="$trip->status->getColor()">{{ $trip->status->getLabel() }}</x-filament::badge>
                    </div>
                    <div style="font-size:12px;opacity:.75;margin:4px 0">
                        {{ $trip->driver?->name ?? '—' }} · {{ $trip->vehicle?->plate ?? '—' }}
                        @if ($trip->driver?->last_seen_at)
                            · <span style="color:{{ $trip->driver->isOnline() ? '#16a34a' : '#94a3b8' }}">● {{ $trip->driver->last_seen_at->diffForHumans() }}</span>
                        @endif
                    </div>
                    <div style="height:6px;border-radius:4px;background:rgba(127,127,127,.2);overflow:hidden">
                        <span style="display:block;height:100%;width:{{ $pct }}%;background:#16a34a"></span>
                    </div>
                    <div style="font-size:12px;margin-top:4px">
                        {{ $done }} / {{ $trip->stops_count }} {{ __('dayanacaq') }}
                        @if ($next) · {{ __('növbəti') }}: {{ $next->customer?->name }} ({{ $next->eta_at?->format('H:i') }}) @endif
                    </div>
                </a>
            @empty
                <div style="opacity:.65">{{ __('Hazırda aktiv reys yoxdur.') }}</div>
            @endforelse
        </div>
    </x-filament::section>
</x-filament-panels::page>
