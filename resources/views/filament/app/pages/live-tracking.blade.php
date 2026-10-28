<x-filament-panels::page>
    @php $trips = $this->activeTrips(); @endphp
    <div wire:poll.20s="refresh"></div>

    <div style="display:flex;flex-wrap:wrap;gap:12px;align-items:end">
        <label style="display:flex;flex-direction:column;gap:4px;font-size:13px;min-width:170px">
            {{ __('Region') }}
            <x-filament::input.wrapper>
                <x-filament::input.select wire:model.live="regionId">
                    <option value="">{{ __('Hamısı') }}</option>
                    @foreach ($this->regions() as $r)<option value="{{ $r->id }}">{{ $r->name }}</option>@endforeach
                </x-filament::input.select>
            </x-filament::input.wrapper>
        </label>
        <label style="display:flex;flex-direction:column;gap:4px;font-size:13px;min-width:200px">
            {{ __('Sürücü') }}
            <x-filament::input.wrapper>
                <x-filament::input.select wire:model.live="driverId">
                    <option value="">{{ __('Hamısı') }}</option>
                    @foreach ($this->drivers() as $d)<option value="{{ $d->id }}">{{ $d->code }} · {{ $d->name }}</option>@endforeach
                </x-filament::input.select>
            </x-filament::input.wrapper>
        </label>
        <label style="display:flex;flex-direction:column;gap:4px;font-size:13px;min-width:160px">
            {{ __('Status') }}
            <x-filament::input.wrapper>
                <x-filament::input.select wire:model.live="status">
                    <option value="">{{ __('Hazır + yolda') }}</option>
                    <option value="in_progress">{{ __('Yolda') }}</option>
                    <option value="ready">{{ __('Hazır (başlamayıb)') }}</option>
                </x-filament::input.select>
            </x-filament::input.wrapper>
        </label>
        <label style="display:flex;flex-direction:column;gap:4px;font-size:13px;flex:1;min-width:220px">
            {{ __('Axtarış') }}
            <x-filament::input.wrapper>
                <x-filament::input type="search" wire:model.live.debounce.400ms="search" placeholder="{{ __('Reys №, maşın, sənəd №, müştəri') }}" />
            </x-filament::input.wrapper>
        </label>
        <label style="display:flex;align-items:center;gap:6px;font-size:13px;padding-bottom:8px">
            <x-filament::input.checkbox wire:model.live="onlineOnly" /> {{ __('Yalnız onlayn') }}
        </label>
        <label style="display:flex;align-items:center;gap:6px;font-size:13px;padding-bottom:8px">
            <x-filament::input.checkbox wire:model.live="showTracks" /> {{ __('Marşrut izi') }}
        </label>
        @if ($this->hasFilters())
            <x-filament::button color="gray" size="sm" icon="heroicon-o-x-mark" wire:click="resetFilters">{{ __('Təmizlə') }}</x-filament::button>
        @endif
    </div>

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
