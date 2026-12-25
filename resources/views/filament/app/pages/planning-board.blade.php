<x-filament-panels::page>
    @php
        $pool = $this->pool;
        $poolKg = $pool->whereIn('id', $selectedOrders)->sum('total_weight_kg');
        $zones = $pool->groupBy('zone_id');
    @endphp

    <div style="display:flex;flex-wrap:wrap;gap:12px;align-items:end">
        <label style="display:flex;flex-direction:column;gap:4px;font-size:13px">
            {{ __('Tarix') }}
            <x-filament::input.wrapper>
                <x-filament::input type="date" wire:model.live="date" />
            </x-filament::input.wrapper>
        </label>
        <label style="display:flex;flex-direction:column;gap:4px;font-size:13px;min-width:220px">
            {{ __('Anbar') }}
            <x-filament::input.wrapper>
                <x-filament::input.select wire:model.live="warehouseId">
                    @foreach ($this->warehouses as $w)
                        <option value="{{ $w->id }}">{{ $w->name }}</option>
                    @endforeach
                </x-filament::input.select>
            </x-filament::input.wrapper>
        </label>
        <label style="display:flex;flex-direction:column;gap:4px;font-size:13px;flex:1;min-width:200px">
            {{ __('Axtarış') }}
            <x-filament::input.wrapper>
                <x-filament::input type="search" wire:model.live.debounce.400ms="search" placeholder="{{ __('Sifariş nömrəsi, müştəri') }}" />
            </x-filament::input.wrapper>
        </label>
    </div>

    @if (! $this->warehouse?->hasLocation())
        <x-filament::section>
            <span style="color:#dc2626">{{ __('Seçilmiş anbarın koordinatları yoxdur — avtomatik planlama üçün Kataloq → Anbarlar bölməsində enlik/uzunluq daxil edin.') }}</span>
        </x-filament::section>
    @endif

    <div style="display:grid;grid-template-columns:minmax(0,1fr);gap:16px" class="qsl-planning-grid">
        <style>
            @media (min-width: 1100px) { .qsl-planning-grid { grid-template-columns: minmax(0, 3fr) minmax(340px, 2fr) !important; } }
            .qsl-row { display:flex; gap:8px; align-items:center; padding:6px 4px; border-bottom:1px solid rgba(127,127,127,.15); font-size:13px; }
            .qsl-row:hover { background: rgba(127,127,127,.06); }
            .qsl-muted { opacity:.65; font-size:12px; }
            .qsl-dot { width:10px; height:10px; border-radius:999px; flex:none; }
            .qsl-bar { height:6px; border-radius:4px; background:rgba(127,127,127,.2); overflow:hidden; }
            .qsl-bar > span { display:block; height:100%; }
        </style>

        <x-filament::section style="padding:0">
            <div wire:ignore x-data="qslPlanningMap(@js($this->mapData()))" style="height:640px;border-radius:12px;overflow:hidden">
                <div x-ref="map" style="height:100%;width:100%"></div>
            </div>
        </x-filament::section>

        <div style="display:flex;flex-direction:column;gap:16px">
            <x-filament::section>
                <x-slot name="heading">
                    {{ __('Planlanmamış sifarişlər') }} ({{ $pool->count() }})
                </x-slot>
                <x-slot name="afterHeader">
                    <x-filament::link tag="button" wire:click="toggleAllOrders" size="sm">
                        {{ count($selectedOrders) === $pool->count() && $pool->isNotEmpty() ? __('Seçimi ləğv et') : __('Hamısını seç') }}
                    </x-filament::link>
                </x-slot>

                <div style="display:flex;flex-wrap:wrap;gap:6px;margin-bottom:8px">
                    @foreach ($zones as $zoneId => $zoneOrders)
                        @php $zone = $zoneOrders->first()->zone; @endphp
                        <x-filament::badge tag="button" wire:click="selectZone({{ $zoneId ?: 'null' }})" color="gray">
                            <span class="qsl-dot" style="display:inline-block;background:{{ $zone?->color ?? '#64748b' }}"></span>
                            {{ $zone?->name ?? __('Zonasız') }} · {{ $zoneOrders->count() }}
                        </x-filament::badge>
                    @endforeach
                </div>

                <div style="max-height:330px;overflow:auto">
                    @forelse ($pool as $order)
                        <label class="qsl-row" wire:key="o-{{ $order->id }}">
                            <x-filament::input.checkbox wire:model.live="selectedOrders" value="{{ $order->id }}" />
                            <span class="qsl-dot" style="background:{{ $order->zone?->color ?? '#64748b' }}"></span>
                            <span style="flex:1;min-width:0">
                                <span style="font-weight:600">{{ $order->customer->name }}</span>
                                <span class="qsl-muted">· {{ $order->number }}</span><br>
                                <span class="qsl-muted">
                                    {{ number_format($order->total_weight_kg, 1) }} kq · {{ number_format((float) $order->total_amount, 2) }}
                                    @if (! $order->point()) · <span style="color:#dc2626">{{ __('koordinat yoxdur') }}</span> @endif
                                    @if ($order->status->value === 'failed') · <span style="color:#d97706">{{ __('təkrar') }}</span> @endif
                                </span>
                            </span>
                        </label>
                    @empty
                        <div class="qsl-muted">{{ __('Bu tarix üçün planlanmamış sifariş yoxdur.') }}</div>
                    @endforelse
                </div>
                <div class="qsl-muted" style="margin-top:8px">
                    {{ __('Seçilib') }}: {{ count($selectedOrders) }} · {{ number_format($poolKg, 1) }} kq
                </div>
            </x-filament::section>

            <x-filament::section>
                <x-slot name="heading">{{ __('Avtomatik planlama') }}</x-slot>
                <div style="max-height:180px;overflow:auto">
                    @forelse ($this->vehicles as $vehicle)
                        <label class="qsl-row" wire:key="v-{{ $vehicle->id }}">
                            <x-filament::input.checkbox wire:model.live="selectedVehicles" value="{{ $vehicle->id }}" />
                            <span style="flex:1">
                                <span style="font-weight:600">{{ $vehicle->plate }}</span>
                                <span class="qsl-muted">{{ $vehicle->name }}</span>
                            </span>
                            <span class="qsl-muted">{{ number_format($vehicle->capacity_kg) }} kq · {{ $vehicle->capacity_m3 }} m³</span>
                        </label>
                    @empty
                        <div class="qsl-muted">{{ __('Aktiv maşın yoxdur.') }}</div>
                    @endforelse
                </div>
                <div style="display:flex;gap:8px;margin-top:12px;flex-wrap:wrap">
                    <label style="display:flex;align-items:center;gap:6px;font-size:13px" title="{{ __('Tutuma sığmayan sifarişlər həmin maşınların növbəti reysinə yüklənir') }}">
                        {{ __('Maşına reys') }}
                        <x-filament::input.wrapper>
                            <x-filament::input.select wire:model="tripsPerVehicle">
                                @foreach ([1, 2, 3, 4] as $n)<option value="{{ $n }}">{{ $n }}</option>@endforeach
                            </x-filament::input.select>
                        </x-filament::input.wrapper>
                    </label>
                    <x-filament::button wire:click="autoPlan" icon="heroicon-o-sparkles" wire:loading.attr="disabled" wire:target="autoPlan">
                        {{ count($selectedOrders) ? __('Seçilənləri planla') : __('Hamısını planla') }}
                    </x-filament::button>
                    <x-filament::button wire:click="autoPlanByZones" color="gray" icon="heroicon-o-map-pin" wire:loading.attr="disabled" wire:target="autoPlanByZones"
                        tooltip="{{ __('Hər zonanın sifarişləri Zona bölgüsündə həmin zonaya təyin olunmuş maşın və sürücülərə verilir.') }}">
                        {{ __('Zonalar üzrə planla') }}
                    </x-filament::button>
                    <x-filament::button tag="a" :href="\App\Filament\App\Pages\GroupBuilder::getUrl()" color="gray" icon="heroicon-o-squares-plus">
                        {{ __('Yükləmə əməliyyatı') }}
                    </x-filament::button>
                </div>
                <p class="qsl-muted" style="margin-top:8px">
                    {{ __('Maşın tutumu (kq, m³), müştərinin qəbul saatları və sürücünün iş növbəsi nəzərə alınır. Hər maşın üçün qaralama reys yaradılır.') }}
                </p>
            </x-filament::section>

            <x-filament::section collapsible collapsed>
                <x-slot name="heading">{{ __('Seçilənlərdən əl ilə reys') }}</x-slot>
                <div style="display:grid;gap:8px">
                    <x-filament::input.wrapper>
                        <x-filament::input.select wire:model="manualVehicleId">
                            <option value="">{{ __('Maşın (sonra da seçmək olar)') }}</option>
                            @foreach ($this->vehicles as $vehicle)
                                <option value="{{ $vehicle->id }}">{{ $vehicle->plate }}</option>
                            @endforeach
                        </x-filament::input.select>
                    </x-filament::input.wrapper>
                    <x-filament::input.wrapper>
                        <x-filament::input.select wire:model="manualDriverId">
                            <option value="">{{ __('Sürücü (sonra da seçmək olar)') }}</option>
                            @foreach ($this->driverOptions as $group => $drivers)
                                <optgroup label="{{ $group }}">
                                    @foreach ($drivers as $id => $name)
                                        <option value="{{ $id }}">{{ $name }}</option>
                                    @endforeach
                                </optgroup>
                            @endforeach
                        </x-filament::input.select>
                    </x-filament::input.wrapper>
                    <x-filament::button color="gray" wire:click="createManualTrip" icon="heroicon-o-plus">{{ __('Reys yarat') }}</x-filament::button>
                </div>
            </x-filament::section>
        </div>
    </div>

    <x-filament::section>
        <x-slot name="heading">{{ __('Günün reysləri') }} ({{ $this->trips->count() }})</x-slot>
        @forelse ($this->trips as $trip)
            @php $util = $trip->weightUtilization(); @endphp
            <div class="qsl-row" wire:key="t-{{ $trip->id }}">
                <x-filament::badge :color="$trip->status->getColor()">{{ $trip->status->getLabel() }}</x-filament::badge>
                <a href="{{ $this->tripUrl($trip) }}" style="font-weight:600;min-width:120px">{{ $trip->number }}</a>
                <span style="flex:1">
                    {{ $trip->vehicle?->plate ?? '—' }} · {{ $trip->driver?->name ?? __('sürücü yoxdur') }}
                    <span class="qsl-muted">· {{ $trip->stops_count }} {{ __('dayanacaq') }} · {{ number_format($trip->planned_distance_m / 1000, 1) }} km · {{ gmdate('G:i', $trip->planned_duration_s) }} {{ __('saat') }}</span>
                </span>
                <span style="width:140px">
                    <span class="qsl-muted">{{ number_format($trip->total_weight_kg) }} kq @if($util !== null) ({{ $util }}%) @endif</span>
                    @if ($util !== null)
                        <div class="qsl-bar"><span style="width:{{ min(100, $util) }}%;background:{{ $util > 100 ? '#dc2626' : ($util > 85 ? '#d97706' : '#16a34a') }}"></span></div>
                    @endif
                </span>
                @if ($trip->status->isEditable() && count($selectedOrders))
                    <x-filament::button size="xs" color="gray" wire:click="addToTrip({{ $trip->id }})">{{ __('Seçilənləri əlavə et') }}</x-filament::button>
                @endif
            </div>
        @empty
            <div class="qsl-muted">{{ __('Bu tarix üçün reys yoxdur.') }}</div>
        @endforelse
    </x-filament::section>
</x-filament-panels::page>
