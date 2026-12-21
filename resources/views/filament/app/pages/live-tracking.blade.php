<x-filament-panels::page>
    @php
        $trips = $this->activeTrips();
        $selected = $this->selectedTrip($trips);
        $summaries = $trips->mapWithKeys(fn ($t) => [$t->id => $this->tripSummary($t)]);
        $sel = $selected ? $summaries[$selected->id] : null;
        $chip = ['go' => 'qsl-chip-go', 'late' => 'qsl-chip-late', 'ready' => 'qsl-chip-ready'];
        $label = ['go' => __('Yolda'), 'late' => __('Gecikir'), 'ready' => __('Hazır')];
        $bar = ['go' => '', 'late' => 'is-late', 'ready' => 'is-idle'];
        $statusTabs = ['' => __('Hamısı'), 'in_progress' => __('Yolda'), 'ready' => __('Hazır')];
    @endphp
    <div wire:poll.20s="refresh"></div>

    <div class="qsl-dispatch">
        <aside class="qsl-card qsl-dispatch-list">
            <div style="padding:16px 18px 12px;display:flex;flex-direction:column;gap:12px">
                <div style="display:flex;justify-content:space-between;align-items:center">
                    <h2 style="margin:0;font-size:18px;font-weight:700">{{ __('Maşınlar') }}
                        <span class="qsl-chip qsl-chip-idle" style="vertical-align:2px">{{ $trips->count() }}</span></h2>
                    <label style="display:flex;align-items:center;gap:6px;font-size:12px" class="qsl-muted">
                        <x-filament::input.checkbox wire:model.live="onlineOnly" /> {{ __('Onlayn') }}
                    </label>
                </div>
                <label class="qsl-search">
                    <x-filament::icon icon="heroicon-o-magnifying-glass" style="width:16px;height:16px" />
                    <input type="search" wire:model.live.debounce.400ms="search" placeholder="{{ __('Reys №, maşın, sənəd №, müştəri') }}" aria-label="{{ __('Axtarış') }}">
                </label>
                <div class="qsl-tabs" role="group" aria-label="{{ __('Status') }}">
                    @foreach ($statusTabs as $value => $text)
                        <button type="button" class="qsl-tab" wire:click="$set('status', '{{ $value }}')" aria-pressed="{{ $this->status === $value ? 'true' : 'false' }}">{{ $text }}</button>
                    @endforeach
                </div>
                <div style="display:flex;gap:8px">
                    <x-filament::input.wrapper style="flex:1">
                        <x-filament::input.select wire:model.live="regionId" aria-label="{{ __('Region') }}">
                            <option value="">{{ __('Bütün regionlar') }}</option>
                            @foreach ($this->regions() as $r)<option value="{{ $r->id }}">{{ $r->name }}</option>@endforeach
                        </x-filament::input.select>
                    </x-filament::input.wrapper>
                    <x-filament::input.wrapper style="flex:1">
                        <x-filament::input.select wire:model.live="driverId" aria-label="{{ __('Sürücü') }}">
                            <option value="">{{ __('Bütün sürücülər') }}</option>
                            @foreach ($this->drivers() as $d)<option value="{{ $d->id }}">{{ $d->name }}</option>@endforeach
                        </x-filament::input.select>
                    </x-filament::input.wrapper>
                </div>
                @if ($this->hasFilters())
                    <button type="button" class="qsl-btn" wire:click="resetFilters" style="align-self:flex-start">{{ __('Filtrləri təmizlə') }}</button>
                @endif
            </div>
            <div class="qsl-vlist">
                @forelse ($trips as $trip)
                    @php $s = $summaries[$trip->id]; @endphp
                    <button type="button" class="qsl-vcard" wire:key="trip-{{ $trip->id }}" wire:click="selectTrip({{ $trip->id }})" aria-pressed="{{ $selected?->id === $trip->id ? 'true' : 'false' }}">
                        <div class="qsl-vcard-top">
                            <x-filament::icon icon="heroicon-o-truck" style="width:28px;height:28px;color:var(--qsl-muted);flex:none" />
                            <div style="flex:1;min-width:0">
                                <div class="qsl-mono" style="font-size:14px">{{ $trip->vehicle?->plate ?? $trip->number }}</div>
                                <div class="qsl-muted" style="font-size:13px;white-space:nowrap;overflow:hidden;text-overflow:ellipsis">
                                    {{ $trip->driver?->name ?? '—' }}
                                    @if ($trip->driver?->last_seen_at)
                                        <span style="color:{{ $trip->driver->isOnline() ? '#16a34a' : '#9ca3af' }}" title="{{ $trip->driver->last_seen_at->diffForHumans() }}">●</span>
                                    @endif
                                </div>
                            </div>
                            <span class="qsl-chip {{ $chip[$s['state']] }}">{{ $label[$s['state']] }}</span>
                        </div>
                        <div class="qsl-vcard-meta">
                            <span>{{ $trip->number }} · {{ $s['done'] }}/{{ $s['total'] }}</span>
                            <span>@if ($s['next']?->eta_at){{ __('növbəti') }} {{ $s['next']->eta_at->format('H:i') }}@elseif ($s['eta'])ETA {{ $s['eta'] }}@endif</span>
                        </div>
                        <div class="qsl-bar"><span class="{{ $bar[$s['state']] }}" style="width:{{ $s['pct'] }}%"></span></div>
                    </button>
                @empty
                    <div class="qsl-muted" style="padding:20px 18px">{{ __('Hazırda aktiv reys yoxdur.') }}</div>
                @endforelse
            </div>
        </aside>

        <section class="qsl-dispatch-main">
            <div class="qsl-map" wire:ignore x-data="qslDispatchMap(@js($this->mapData()))">
                <div x-ref="map" style="height:100%;width:100%"></div>
                <label style="position:absolute;top:12px;right:12px;z-index:500;display:flex;align-items:center;gap:6px;background:#fff;color:#111827;border-radius:10px;padding:7px 11px;font-size:13px;font-weight:600;box-shadow:0 1px 3px rgba(0,0,0,.12)">
                    <x-filament::input.checkbox wire:model.live="showTracks" /> {{ __('GPS izi') }}
                </label>
            </div>

            @if ($selected && $sel)
                <div class="qsl-card" style="padding:18px 20px">
                    <div class="qsl-trip-head">
                        <div style="flex:1;min-width:220px">
                            <div style="display:flex;gap:10px;align-items:center;flex-wrap:wrap">
                                <span class="qsl-mono" style="font-size:17px">{{ $selected->vehicle?->plate ?? '—' }}</span>
                                <span class="qsl-chip {{ $chip[$sel['state']] }}">{{ $label[$sel['state']] }}</span>
                            </div>
                            <div class="qsl-muted" style="font-size:13px;margin-top:2px">
                                {{ trim(($selected->vehicle?->brand ?? '').' '.($selected->vehicle?->model ?? '')) ?: ($selected->vehicle?->type?->getLabel() ?? '—') }} · {{ $selected->driver?->name ?? '—' }}
                                @if ($selected->driver?->phone) · <a href="tel:{{ $selected->driver->phone }}">{{ $selected->driver->phone }}</a>@endif
                                · {{ __('Reys') }} {{ $selected->number }}
                            </div>
                        </div>
                        <a class="qsl-btn" href="{{ \App\Filament\App\Pages\LoadPlanBoard::getUrl(['trip' => $selected->id]) }}">{{ __('Yükləmə planı') }}</a>
                        <a class="qsl-btn qsl-btn-primary" href="{{ \App\Filament\App\Resources\Trips\TripResource::getUrl('view', ['record' => $selected]) }}">{{ __('Reysi aç') }}</a>
                    </div>
                    <div class="qsl-trip-stats">
                        <div>{{ __('Növbəti ETA') }}<strong>{{ $sel['next']?->eta_at?->format('H:i') ?? '—' }}</strong></div>
                        <div>{{ __('Qayıdış') }}<strong>{{ $sel['eta'] ?? '—' }}</strong></div>
                        <div>{{ __('Qalan məsafə') }}<strong>{{ $sel['left_km'] }} km</strong></div>
                        <div>{{ __('Yük') }}<strong>{{ number_format($selected->total_weight_kg, 0, '.', ' ') }} {{ __('kq') }}</strong></div>
                        <div>{{ __('Nağd ödəniş') }}<strong>{{ number_format($selected->cod_amount, 2, '.', ' ') }} ₼</strong></div>
                    </div>
                    <ol class="qsl-steps">
                        @foreach ($sel['stops'] as $stop)
                            @php
                                $cls = match (true) {
                                    in_array($stop->status->value, ['failed', 'skipped'], true) => 'is-failed is-done',
                                    $stop->status->isDone() => 'is-done',
                                    $sel['next']?->id === $stop->id => 'is-current',
                                    default => '',
                                };
                            @endphp
                            <li class="qsl-step {{ $cls }}">
                                <div class="qsl-step-line"><span class="qsl-dot">{{ $stop->sequence }}</span><i></i></div>
                                <div style="font-size:13px;font-weight:600;white-space:nowrap;overflow:hidden;text-overflow:ellipsis">{{ $stop->customer?->name }}</div>
                                <div class="qsl-muted" style="font-size:12px">
                                    @if ($stop->status->isDone()){{ $stop->status->getLabel() }} {{ $stop->completed_at?->format('H:i') }}
                                    @else{{ $sel['next']?->id === $stop->id ? __('Növbəti').' · ' : '' }}{{ $stop->eta_at?->format('H:i') ?? $stop->planned_arrival_at?->format('H:i') }}@endif
                                </div>
                            </li>
                        @endforeach
                    </ol>
                </div>
            @endif
        </section>
    </div>
</x-filament-panels::page>
