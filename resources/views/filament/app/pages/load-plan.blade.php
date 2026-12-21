<x-filament-panels::page>
    @php
        $trips = $this->trips();
        $allCards = $this->vehicleCards($trips);
        $cards = $this->filterCards($allCards);
        $trip = $this->trip();
        $plan = $this->plan($trip);
        $fmt = fn ($n, $d = 0) => number_format((float) $n, $d, '.', ' ');
        $stageChip = ['active' => ['qsl-chip-go', __('Yolda')], 'loading' => ['qsl-chip-loading', __('Yüklənir')], 'waiting' => ['qsl-chip-idle', __('Gözləyir')]];
        $stateChip = ['loaded' => ['qsl-chip-go', __('Yüklənib')], 'picked' => ['qsl-chip-loading', __('Rampada')], 'planned' => ['qsl-chip-idle', __('Gözləyir')], 'gone' => ['qsl-chip-idle', __('Təhvil verilib')]];
        $box = fn (bool $cardboard) => $cardboard
            ? ['#f0d3a4', '#d9ab6c', '#c08c4f', '#fbeacb']
            : ['#eef0f3', '#d3d8de', '#b4bcc6', '#f8f9fb'];
    @endphp

    @if (! $trip || ! $plan)
        <div class="qsl-card" style="padding:28px;text-align:center">
            <h1 class="qsl-lp-title" style="margin-bottom:6px">{{ __('Yükləmə planı') }}</h1>
            <div class="qsl-muted">{{ __('Bu gün və sabah üçün aktiv reys yoxdur.') }}</div>
        </div>
    @else
        @php
            $vehicle = $trip->vehicle;
            $pick = $this->pickList($trip);
            $stage = $allCards->firstWhere('trip.id', $trip->id)['stage'] ?? 'waiting';
            $fill = $plan['fill'];
            $lastStop = $trip->stops->sortBy('sequence')->last();
            $editUrl = $this->vehicleEditUrl($trip);
            $createUrl = $this->vehicleCreateUrl();
            $loadedPct = count($plan['orders']) ? round($plan['counts']['loaded'] / max(1, count($plan['orders']) - $plan['counts']['gone']) * 100) : 0;
        @endphp
        <div wire:poll.30s></div>

        {{-- Context bar --}}
        <div class="qsl-lp-head">
            <div>
                <nav class="qsl-crumbs" aria-label="{{ __('Yol') }}">
                    <a href="{{ \App\Filament\App\Resources\Vehicles\VehicleResource::getUrl() }}">{{ __('Maşınlar') }}</a><span>›</span>
                    <span>{{ $vehicle?->plate ?? '—' }}</span><span>›</span><span style="color:var(--qsl-text)">{{ __('Yükləmə planı') }}</span>
                </nav>
                <h1 class="qsl-lp-title">{{ $vehicle?->plate ?? '—' }} · {{ __('Yükləmə planı') }}</h1>
                <div class="qsl-lp-sub">
                    <span class="qsl-chip {{ $stageChip[$stage][0] }}"><x-filament::icon icon="heroicon-s-check-circle" style="width:14px;height:14px" />{{ $stageChip[$stage][1] }}</span>
                    <span>{{ trim(($vehicle?->brand ?? '').' '.($vehicle?->model ?? '')) ?: ($vehicle?->type?->getLabel() ?? '—') }}</span>
                    <span>·</span><span>{{ __('Yük həddi') }} {{ $plan['capacity_kg'] > 0 ? $fmt($plan['capacity_kg']).' '.__('kq') : '—' }}</span>
                    @if ($plan['capacity_m3'] > 0)<span>·</span><span>{{ $fmt($plan['capacity_m3'], 1) }} m³</span>@endif
                    <span>·</span><span>{{ $plan['pallets'] }} {{ __('palet yeri') }}</span>
                    <span>·</span><span>{{ __('Reys') }} {{ $trip->number }}</span>
                    @if (! $plan['custom_photo'] && ($photoUrl = $this->modelPhotoUrl($trip)))
                        <span>·</span><a class="qsl-photo-hint" href="{{ $photoUrl }}"><x-filament::icon icon="heroicon-o-photo" style="width:15px;height:15px" />{{ __('Bu modelin öz fotosunu əlavə et') }}</a>
                    @endif
                </div>
            </div>
            <div class="qsl-lp-actions">
                <button type="button" class="qsl-btn {{ $plan['mode'] === 'balanced' ? 'is-on' : '' }}" wire:click="toggleMode" aria-pressed="{{ $plan['mode'] === 'balanced' ? 'true' : 'false' }}"
                        title="{{ __('Yükü oxlar arasında mərkəzləşdirir, LIFO sırası saxlanılır') }}">
                    <x-filament::icon icon="heroicon-o-arrow-trending-up" style="width:16px;height:16px" />
                    {{ $plan['mode'] === 'balanced' ? __('Optimallaşdırılıb') : __('Optimallaşdır') }}
                </button>
                <a class="qsl-btn" href="{{ route('trips.print', ['trip' => $trip, 'kind' => 'loading']) }}" target="_blank" rel="noopener">
                    <x-filament::icon icon="heroicon-o-arrow-down-tray" style="width:16px;height:16px" />{{ __('Manifesti çap et') }}</a>
                @if ($editUrl)
                    <a class="qsl-btn" href="{{ $editUrl }}"><x-filament::icon icon="heroicon-o-pencil-square" style="width:16px;height:16px" />{{ __('Maşın parametrləri') }}</a>
                @endif
            </div>
        </div>

        <div class="qsl-lp">
            {{-- Left: vehicles --}}
            <aside class="qsl-card qsl-lp-left">
                <div style="padding:14px 14px 10px;display:flex;flex-direction:column;gap:10px">
                    <h2 class="qsl-h" style="font-size:16px">{{ __('Maşınlar') }}</h2>
                    <label class="qsl-search">
                        <x-filament::icon icon="heroicon-o-magnifying-glass" style="width:16px;height:16px" />
                        <input type="search" wire:model.live.debounce.300ms="vehicleSearch" placeholder="{{ __('Axtar...') }}" aria-label="{{ __('Maşın axtar') }}">
                    </label>
                    <div class="qsl-seg" role="group" aria-label="{{ __('Maşın filtri') }}">
                        @foreach (['all' => __('Hamısı'), 'active' => __('Yolda'), 'loading' => __('Yüklənir')] as $key => $text)
                            <button type="button" wire:click="setVehicleTab('{{ $key }}')" aria-pressed="{{ $this->vehicleTab === $key ? 'true' : 'false' }}">
                                {{ $text }} ({{ $key === 'all' ? $allCards->count() : $allCards->where('stage', $key)->count() }})</button>
                        @endforeach
                    </div>
                </div>
                <div class="qsl-vlist">
                    @forelse ($cards as $c)
                        <button type="button" class="qsl-vehicle" wire:key="veh-{{ $c['trip']->id }}" wire:click="selectTrip({{ $c['trip']->id }})" aria-pressed="{{ $c['trip']->id === $trip->id ? 'true' : 'false' }}">
                            <span class="qsl-vehicle-img"><img src="{{ $c['photo'] }}" alt="" loading="lazy"></span>
                            <span style="flex:1;min-width:0">
                                <span style="display:flex;justify-content:space-between;gap:6px;align-items:center">
                                    <b class="qsl-vplate">{{ $c['trip']->vehicle?->plate ?? $c['trip']->number }}</b>
                                    <span class="qsl-chip {{ $stageChip[$c['stage']][0] }}" style="font-size:11px;padding:2px 7px">{{ $stageChip[$c['stage']][1] }}</span>
                                </span>
                                <span class="qsl-muted" style="display:block;font-size:12px;white-space:nowrap;overflow:hidden;text-overflow:ellipsis">{{ $c['trip']->driver?->name ?? '—' }}</span>
                                <span style="display:flex;gap:8px;align-items:center;margin-top:5px">
                                    <span class="qsl-bar" style="flex:1"><span style="width:{{ min(100, $c['fill']) }}%"></span></span>
                                    <span style="font-size:12px;font-weight:600">{{ $c['fill'] }}%</span>
                                </span>
                            </span>
                        </button>
                    @empty
                        <div class="qsl-muted" style="font-size:13px;padding:8px 2px">{{ __('Uyğun maşın yoxdur.') }}</div>
                    @endforelse
                </div>
                @if ($createUrl)
                    <div style="padding:12px 14px;border-top:1px solid var(--qsl-line-soft);margin-top:auto">
                        <a class="qsl-add qsl-add-dark" href="{{ $createUrl }}">+ {{ __('Maşın əlavə et') }}</a>
                    </div>
                @endif
            </aside>

            {{-- Center --}}
            @php
                [$bx, $by, $bw, $bh] = $plan['art']['box'];
                $axleLabel = ['front' => __('Ön ox'), 'rear' => __('Arxa ox'), 'drive' => __('Aparıcı ox'), 'trailer' => __('Qoşqu oxları')];
                $cg = collect($plan['axles'])->firstWhere('key', 'cg');
                // Stats sit inside the cargo space while its back half is free, else below the truck between the axles.
                $lastCol = collect($plan['slots'])->filter(fn ($s) => in_array($s['state'], ['loaded', 'picked', 'planned'], true))->max('col') ?? 0;
                $statsBelow = $lastCol > $plan['cols'] * 0.6;
                $axleX = array_values($plan['art']['axles']);
                $statsX = (count($axleX) > 2 ? $axleX[1] + $axleX[2] : $axleX[0] + $axleX[1]) / 2;
                $vehicleName = trim(($vehicle?->brand ?? '').' '.($vehicle?->model ?? '')) ?: ($vehicle?->type?->getLabel() ?? '');
            @endphp
            <section class="qsl-lp-center">
                <div class="qsl-stage">
                    <div class="qsl-side is-photo" style="--ratio:{{ $plan['ratio'] }}"
                         role="img" aria-label="{{ __('Maşının yandan görünüşü: :u / :p palet yeri dolu', ['u' => $plan['used'], 'p' => $plan['pallets']]) }}">
                        <img src="{{ $plan['photo'] }}" alt="" draggable="false">
                        <div class="qsl-side-box" style="left:{{ $bx }}%;top:{{ $by }}%;width:{{ $bw }}%;height:{{ $bh }}%;--rows:{{ $plan['rows'] }}">
                            @php $i = 0; @endphp
                            @foreach ($plan['columns'] as $column)
                                @php $onBoard = collect($column['stack'])->contains(fn ($s) => in_array($s['state'], ['loaded', 'picked', 'planned'], true)); @endphp
                                <div class="qsl-side-col">
                                    <div class="qsl-skid {{ $onBoard ? '' : 'is-empty' }}"></div>
                                    @foreach ($column['stack'] as $s)
                                        <div class="qsl-crate is-{{ $s['state'] }}" style="--i:{{ $i++ }};--c:{{ $s['color'] ?? 'transparent' }}"
                                             @if ($s['order']) title="{{ $s['id'] }} · {{ $s['order'] }} · {{ $s['customer'] }} · {{ __('dayanacaq') }} {{ $s['stop'] }} · {{ $fmt($s['kg']) }} {{ __('kq') }}{{ $s['m3'] > 0 ? ' · '.$fmt($s['m3'], 2).' m³' : '' }}" @endif>
                                            @if ($s['order'])<span class="qsl-tag">{{ $s['id'] }}</span>@endif
                                        </div>
                                    @endforeach
                                </div>
                            @endforeach
                        </div>
                        @unless ($statsBelow)
                        <div class="qsl-side-stats" style="right:{{ round(100 - $bx - $bw + 1.2, 2) }}%;top:{{ $by + 3 }}%">
                            <div class="qsl-side-pct">
                                <svg viewBox="0 0 36 36" aria-hidden="true"><circle cx="18" cy="18" r="14" fill="none" stroke="#e5e7eb" stroke-width="4.5"/>
                                    <circle cx="18" cy="18" r="14" fill="none" stroke="#111827" stroke-width="4.5" stroke-linecap="round" transform="rotate(-90 18 18)"
                                            stroke-dasharray="{{ round(2 * M_PI * 14 * min(100, $fill) / 100, 1) }} 100"/></svg>
                                <b>{{ $fill }}%</b>
                            </div>
                            <div>{{ __('Çəki') }}: <b>{{ $fmt($plan['weight_kg']) }} / {{ $plan['capacity_kg'] > 0 ? $fmt($plan['capacity_kg']) : '—' }} {{ __('kq') }}</b></div>
                            <div>{{ __('Həcm') }}: <b>{{ $fmt($plan['volume_m3'], 1) }} / {{ $plan['capacity_m3'] > 0 ? $fmt($plan['capacity_m3'], 1) : '—' }} m³</b></div>
                            <div>{{ __('Palet') }}: <b>{{ $plan['used'] }} / {{ $plan['pallets'] }} {{ __('yer') }} · {{ $plan['counts']['loaded'] }} {{ __('yüklənib') }}</b></div>
                            <div class="{{ $cg['level'] === 'ok' ? '' : 'qsl-warn-ink' }}">{{ __('Ağırlıq mərkəzi') }}: <b>{{ $cg['pct'] }}%</b></div>
                        </div>
                        @endunless
                    </div>

                    <div class="qsl-axle-row {{ $statsBelow ? 'has-stats' : '' }}">
                        @if ($statsBelow)
                        <div class="qsl-side-stats is-below" style="left:{{ $statsX }}%">
                            <div class="qsl-side-pct">
                                <svg viewBox="0 0 36 36" aria-hidden="true"><circle cx="18" cy="18" r="14" fill="none" stroke="#e5e7eb" stroke-width="4.5"/>
                                    <circle cx="18" cy="18" r="14" fill="none" stroke="#111827" stroke-width="4.5" stroke-linecap="round" transform="rotate(-90 18 18)"
                                            stroke-dasharray="{{ round(2 * M_PI * 14 * min(100, $fill) / 100, 1) }} 100"/></svg>
                                <b>{{ $fill }}%</b>
                            </div>
                            <div>{{ __('Çəki') }}: <b>{{ $fmt($plan['weight_kg']) }} / {{ $plan['capacity_kg'] > 0 ? $fmt($plan['capacity_kg']) : '—' }} {{ __('kq') }}</b></div>
                            <div>{{ __('Həcm') }}: <b>{{ $fmt($plan['volume_m3'], 1) }} / {{ $plan['capacity_m3'] > 0 ? $fmt($plan['capacity_m3'], 1) : '—' }} m³</b></div>
                            <div>{{ __('Palet') }}: <b>{{ $plan['used'] }} / {{ $plan['pallets'] }} {{ __('yer') }} · {{ $plan['counts']['loaded'] }} {{ __('yüklənib') }}</b></div>
                            <div class="{{ $cg['level'] === 'ok' ? '' : 'qsl-warn-ink' }}">{{ __('Ağırlıq mərkəzi') }}: <b>{{ $cg['pct'] }}%</b></div>
                        </div>
                        @endif
                        @foreach ($plan['axles'] as $a)
                            @continue($a['key'] === 'cg')
                            <div class="qsl-axle" style="left:{{ $plan['art']['axles'][$a['key']] }}%" title="{{ $fmt($a['kg']) }} / {{ $fmt($a['limit']) }} {{ __('kq') }} · {{ __('təxmini') }}">
                                <strong>{{ $a['pct'] }}%</strong>
                                <span class="qsl-axle-bar"><span class="is-{{ $a['level'] }}" style="width:{{ min(100, $a['pct']) }}%"></span></span>
                                <span class="qsl-axle-name">{{ $axleLabel[$a['key']] }}</span>
                                <span class="qsl-muted">{{ __('Ox yükü') }} · {{ $fmt($a['kg']) }} {{ __('kq') }}</span>
                            </div>
                        @endforeach
                    </div>

                    <div class="qsl-top-num" style="margin-left:{{ $bx }}%;width:{{ $bw }}%;grid-template-columns:repeat({{ $plan['cols'] }},minmax(0,1fr))">
                        @for ($c = 1; $c <= $plan['cols']; $c++)<span>{{ $c }}</span>@endfor
                    </div>
                    <div class="qsl-top" role="img" aria-label="{{ __('Yuxarıdan görünüş: döşəmə planı') }}">
                        <div class="qsl-top-cab" style="flex-basis:{{ $bx }}%">
                            @include('filament.app.partials.lp-truck', ['p' => 'top'])
                        </div>
                        <div class="qsl-top-bed" style="flex-basis:{{ $bw }}%;grid-template-columns:repeat({{ $plan['cols'] }},minmax(0,1fr));grid-template-rows:repeat({{ $plan['rows'] }},minmax(0,1fr))">
                            @foreach ($plan['slots'] as $s)
                                <div class="qsl-cell is-{{ $s['state'] }}" style="grid-row:{{ $s['row'] + 1 }};grid-column:{{ $s['col'] }};--c:{{ $s['color'] ?? 'transparent' }}"
                                     title="{{ $s['order'] ? $s['id'].' · '.$s['order'].' · '.$s['customer'].' · '.__('dayanacaq').' '.$s['stop'] : $s['id'].' · '.__('Boş') }}">
                                    <span>{{ $s['id'] }}</span>
                                </div>
                            @endforeach
                        </div>
                    </div>
                    <div class="qsl-top-foot" style="margin-left:{{ $bx }}%">
                        <div class="qsl-legend">
                            <span><i class="qsl-cell is-loaded" style="--c:#e2bf94"></i>{{ __('Yüklənib') }}</span>
                            <span><i class="qsl-cell is-picked" style="--c:#e2bf94"></i>{{ __('Rampada') }}</span>
                            <span><i class="qsl-cell is-planned" style="--c:#e2bf94"></i>{{ __('Planlı') }}</span>
                            <span><i class="qsl-cell is-free"></i>{{ __('Boş') }}</span>
                        </div>
                        <span class="qsl-muted">
                            {{ __('Sıralar') }} {{ implode(', ', array_map(fn ($r) => chr(65 + $r), range(0, $plan['rows'] - 1))) }} ·
                            @if ($plan['mode'] === 'balanced')
                                {{ $plan['shift'] > 0 ? __('balans: yük :n sütun geri çəkilib', ['n' => $plan['shift']]) : __('balans: sürüşdürməyə yer yoxdur') }}
                            @else
                                {{ __('LIFO: son dayanacaq önə') }}
                            @endif
                            · {{ __('ox yükləri təxminidir') }}
                        </span>
                    </div>

                    @if ($plan['overweight'] || $plan['overflow'])
                        <div class="qsl-alert" role="alert" style="margin-top:12px">
                            @if ($plan['overweight'])<div><b>{{ __('Yük həddi aşılır.') }}</b> {{ __('Ümumi çəki maşının yük həddindən çoxdur.') }}</div>@endif
                            @if ($plan['overflow'])<div><b>{{ __('Yer çatmır:') }}</b> {{ implode(', ', $plan['overflow']) }}</div>@endif
                        </div>
                    @endif
                </div>

                @php
                    $pickState = $pick?->picked_at || in_array($pick?->status, ['picked', 'loaded'], true) ? 'done' : ($pick ? 'active' : 'todo');
                    $loadState = $pick?->loaded_at || $trip->status === \App\Enums\TripStatus::InProgress ? 'done' : ($plan['counts']['loaded'] + $plan['counts']['staged'] > 0 ? 'active' : 'todo');
                    $departState = $trip->started_at ? 'done' : ($loadState === 'done' ? 'active' : 'todo');
                @endphp
                <div class="qsl-card qsl-tl">
                    <div class="qsl-tl-who">
                        <span class="qsl-avatar">{{ \Illuminate\Support\Str::of($trip->driver?->name ?? '?')->explode(' ')->map(fn ($p) => mb_substr($p, 0, 1))->take(2)->implode('') }}</span>
                        <span><small>{{ __('Sürücü və dispetç') }}</small><b>{{ $trip->driver?->name ?? __('Təyin edilməyib') }}</b></span>
                    </div>
                    <div class="qsl-tl-item is-{{ $pickState }}">
                        <x-filament::icon icon="heroicon-o-clipboard-document-check" />
                        <span><small>{{ __('Yığım') }}</small><b>{{ $pick?->picked_at?->format('H:i') ?? ($pick ? __('davam edir') : __('başlamayıb')) }}</b></span>
                    </div>
                    <i class="qsl-tl-line" aria-hidden="true"></i>
                    <div class="qsl-tl-item is-{{ $loadState }}">
                        <x-filament::icon icon="heroicon-o-truck" />
                        <span><small>{{ __('Yükləmə') }}</small><b>{{ $pick?->loaded_at?->format('H:i') ?? ($loadState === 'done' ? __('tamamlanıb') : $loadedPct.'%') }}
                            @if ($loadState === 'active')<em>{{ __('davam edir') }}</em>@endif</b></span>
                    </div>
                    <i class="qsl-tl-line" aria-hidden="true"></i>
                    <div class="qsl-tl-item is-{{ $departState }}">
                        <x-filament::icon icon="heroicon-o-clock" />
                        <span><small>{{ $trip->started_at ? __('Çıxış') : __('Planlı çıxış') }}</small><b>{{ ($trip->started_at ?? $trip->planned_start_at)?->format('H:i') ?? '—' }}</b></span>
                    </div>
                    <i class="qsl-tl-line" aria-hidden="true"></i>
                    <div class="qsl-tl-item" style="min-width:0;flex:1 1 160px">
                        <x-filament::icon icon="heroicon-o-map-pin" />
                        <span style="min-width:0"><small>{{ __('Marşrut') }} · {{ $trip->stops_count }} {{ __('dayanacaq') }}</small>
                            <b style="display:block;white-space:nowrap;overflow:hidden;text-overflow:ellipsis">{{ $trip->warehouse?->name ?? '—' }} → {{ $lastStop?->customer?->name ?? '—' }}</b></span>
                    </div>
                </div>
            </section>

            {{-- Right: manifest --}}
            <aside class="qsl-card qsl-lp-right">
                <div style="padding:14px 14px 10px;display:flex;flex-direction:column;gap:10px">
                    <h2 class="qsl-h" style="font-size:16px">{{ __('Yük manifesti və növbə') }}</h2>
                    <div class="qsl-seg" role="group" aria-label="{{ __('Manifest filtri') }}">
                        @foreach (['loaded' => [__('Yüklənib'), $plan['counts']['loaded']], 'staged' => [__('Rampada'), $plan['counts']['staged']], 'remaining' => [__('Qalan'), $plan['counts']['remaining']]] as $key => [$text, $n])
                            <button type="button" wire:click="setManifestTab('{{ $this->manifestTab === $key ? 'all' : $key }}')" aria-pressed="{{ $this->manifestTab === $key ? 'true' : 'false' }}">{{ $text }} ({{ $n }})</button>
                        @endforeach
                    </div>
                </div>
                <div class="qsl-mlist">
                    @forelse ($this->manifest($plan) as $o)
                        <div class="qsl-mcard" wire:key="ord-{{ $o['id'] }}">
                            @php [$t1, $t2, $t3, $tape] = $box(in_array($o['state'], ['loaded', 'picked'], true)); @endphp
                            <svg class="qsl-box3d" viewBox="0 0 44 44" aria-hidden="true">
                                <path d="M22 4 40 12 22 20 4 12Z" fill="{{ $t1 }}"/><path d="M4 12 22 20V40L4 32Z" fill="{{ $t2 }}"/><path d="M22 20 40 12V32L22 40Z" fill="{{ $t3 }}"/>
                                <path d="M13 8 31 16V22" fill="none" stroke="{{ $tape }}" stroke-width="3" opacity=".9"/>
                                <path d="M4 12 22 20 40 12M22 20V40" fill="none" stroke="rgba(0,0,0,.12)" stroke-width="1"/>
                            </svg>
                            <span style="flex:1;min-width:0">
                                <span style="display:flex;justify-content:space-between;gap:6px;align-items:center">
                                    <b class="qsl-vplate">{{ $o['number'] }}</b>
                                    <span class="qsl-chip {{ $stateChip[$o['state']][0] }}" style="font-size:11px;padding:2px 7px">{{ $stateChip[$o['state']][1] }}</span>
                                </span>
                                <span class="qsl-muted" style="display:block;font-size:12px;white-space:nowrap;overflow:hidden;text-overflow:ellipsis">
                                    D{{ $o['stop'] }} · {{ $o['customer'] }}@if ($o['is_return']) · {{ __('İadə') }}@endif</span>
                                <span style="display:block;font-size:12px;margin-top:2px">
                                    {{ $o['pallets'] }} {{ __('palet') }} <span class="qsl-sep">|</span> {{ $fmt($o['kg']) }} {{ __('kq') }}@if ($o['slots']) · <span style="color:var(--qsl-blue-ink);font-weight:600">{{ implode(', ', $o['slots']) }}</span>@endif</span>
                            </span>
                        </div>
                    @empty
                        <div class="qsl-muted" style="font-size:13px;padding:8px 2px">{{ __('Bu bölmədə sifariş yoxdur.') }}</div>
                    @endforelse
                </div>
                <div style="padding:12px 14px;border-top:1px solid var(--qsl-line-soft)">
                    <a class="qsl-add" href="{{ $this->tripUrl($trip) }}">+ {{ __('Sifariş əlavə et') }}</a>
                </div>
            </aside>
        </div>
    @endif
</x-filament-panels::page>
