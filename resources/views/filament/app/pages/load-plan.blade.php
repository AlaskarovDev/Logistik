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
        $truckIcon = '<svg width="54" height="30" viewBox="0 0 54 30" aria-hidden="true"><rect x="1" y="4" width="34" height="18" rx="2" fill="#e5e7eb" stroke="#94a3b8"/><path d="M36 9h9l7 7v6H36z" fill="#475569"/><rect x="40" y="11" width="6" height="5" rx="1" fill="#cbd5e1"/><circle cx="11" cy="25" r="4" fill="#111827"/><circle cx="44" cy="25" r="4" fill="#111827"/></svg>';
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
            $circ = 2 * M_PI * 26;
            $lastStop = $trip->stops->sortBy('sequence')->last();
            $editUrl = $this->vehicleEditUrl($trip);
            $createUrl = $this->vehicleCreateUrl();
            $axleLabel = ['front' => __('Ön ox'), 'rear' => __('Arxa ox'), 'cg' => __('Ağırlıq mərkəzi')];
            $axleNote = ['ok' => __('normada'), 'warn' => __('həddə yaxın'), 'over' => __('aşılıb')];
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
                <h1 class="qsl-lp-title"><span class="qsl-mono">{{ $vehicle?->plate ?? '—' }}</span> · {{ __('Yükləmə planı') }}</h1>
                <div class="qsl-lp-sub">
                    <span class="qsl-chip {{ $stageChip[$stage][0] }}">● {{ $stageChip[$stage][1] }}</span>
                    <span>{{ trim(($vehicle?->brand ?? '').' '.($vehicle?->model ?? '')) ?: ($vehicle?->type?->getLabel() ?? '—') }}</span>
                    <span>·</span><span>{{ __('Yük həddi') }} {{ $plan['capacity_kg'] > 0 ? $fmt($plan['capacity_kg']).' '.__('kq') : '—' }}</span>
                    @if ($plan['capacity_m3'] > 0)<span>·</span><span>{{ $fmt($plan['capacity_m3'], 1) }} m³</span>@endif
                    <span>·</span><span>{{ $plan['pallets'] }} {{ __('palet yeri') }}</span>
                    <span>·</span><span>{{ __('Reys') }} {{ $trip->number }}</span>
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
                <div style="display:flex;flex-direction:column;gap:8px;padding:0 14px 14px;max-height:640px;overflow-y:auto">
                    @forelse ($cards as $c)
                        <button type="button" class="qsl-vehicle" wire:key="veh-{{ $c['trip']->id }}" wire:click="selectTrip({{ $c['trip']->id }})" aria-pressed="{{ $c['trip']->id === $trip->id ? 'true' : 'false' }}">
                            <span class="qsl-vehicle-img">{!! $truckIcon !!}</span>
                            <span style="flex:1;min-width:0">
                                <span style="display:flex;justify-content:space-between;gap:6px;align-items:center">
                                    <span class="qsl-mono" style="font-size:13px">{{ $c['trip']->vehicle?->plate ?? $c['trip']->number }}</span>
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
            <section class="qsl-lp-center">
                <div class="qsl-card" style="padding:18px 20px;display:flex;flex-direction:column;gap:10px">
                    <div style="display:flex;flex-wrap:wrap;justify-content:space-between;gap:12px;align-items:center">
                        <div>
                            <h2 class="qsl-h">{{ __('Yandan görünüş') }}</h2>
                            <div class="qsl-muted" style="font-size:12px;margin-top:2px">
                                @if ($plan['mode'] === 'balanced')
                                    {{ $plan['shift'] > 0 ? __('Balans rejimi: yük :n sütun geri, oxlar arasına çəkilib; LIFO sırası saxlanılıb.', ['n' => $plan['shift']]) : __('Balans rejimi: yük bütün uzunluğu tutur, sürüşdürməyə yer yoxdur.') }}
                                @else
                                    {{ __('LIFO: son dayanacağın yükü önə, ilk dayanacağınkı qapıya yaxın.') }}
                                @endif
                            </div>
                        </div>
                        <div class="qsl-gauge">
                            <div class="qsl-gauge-ring" role="img" aria-label="{{ __('Doluluq :p%', ['p' => $fill]) }}">
                                <svg viewBox="0 0 64 64" aria-hidden="true"><circle cx="32" cy="32" r="26" fill="none" stroke="#e5e7eb" stroke-width="7"/>
                                    <circle cx="32" cy="32" r="26" fill="none" stroke="#2563eb" stroke-width="7" stroke-linecap="round" stroke-dasharray="{{ round($circ * min(100, $fill) / 100, 1) }} {{ round($circ, 1) }}"/></svg>
                                <b>{{ $fill }}%</b>
                            </div>
                            <dl>
                                <dt>{{ __('Çəki') }}</dt><dd>{{ $fmt($plan['weight_kg']) }} / {{ $plan['capacity_kg'] > 0 ? $fmt($plan['capacity_kg']) : '—' }} {{ __('kq') }}</dd>
                                <dt>{{ __('Həcm') }}</dt><dd>{{ $fmt($plan['volume_m3'], 1) }} / {{ $plan['capacity_m3'] > 0 ? $fmt($plan['capacity_m3'], 1) : '—' }} m³</dd>
                                <dt>{{ __('Palet') }}</dt><dd>{{ $plan['used'] }} / {{ $plan['pallets'] }} · {{ $plan['counts']['loaded'] }} {{ __('sifariş yüklənib') }}</dd>
                            </dl>
                        </div>
                    </div>

                    <div class="qsl-side" role="img" aria-label="{{ __('Maşının yandan görünüşü: :u / :p palet yeri dolu', ['u' => $plan['used'], 'p' => $plan['pallets']]) }}">
                        <svg viewBox="0 0 1000 300" aria-hidden="true">
                            <rect x="208" y="16" width="780" height="200" rx="5" fill="#f8fafc" stroke="#cbd5e1" stroke-width="3"/>
                            <path d="M24 222 V104 C24 74 42 54 72 52 H160 C182 52 194 66 198 86 L206 128 V222Z" fill="#f1f5f9" stroke="#94a3b8" stroke-width="3"/>
                            <path d="M58 70 H150 L166 124 H48 V82 C48 75 52 70 58 70Z" fill="#cbd5e1"/>
                            <rect x="150" y="140" width="38" height="8" rx="2" fill="#94a3b8"/>
                            <rect x="18" y="206" width="186" height="20" rx="4" fill="#334155"/>
                            <rect x="196" y="216" width="794" height="14" rx="3" fill="#475569"/>
                            <rect x="390" y="230" width="140" height="18" rx="3" fill="#94a3b8"/>
                            <g fill="#111827"><circle cx="108" cy="246" r="34"/><circle cx="760" cy="246" r="34"/><circle cx="846" cy="246" r="34"/></g>
                            <g fill="#9ca3af"><circle cx="108" cy="246" r="14"/><circle cx="760" cy="246" r="14"/><circle cx="846" cy="246" r="14"/></g>
                        </svg>
                        <div class="qsl-side-box" style="--rows:{{ $plan['rows'] }}">
                            @php $i = 0; @endphp
                            @foreach ($plan['columns'] as $column)
                                <div class="qsl-side-col">
                                    @foreach ($column['stack'] as $s)
                                        <div class="qsl-pallet is-{{ $s['state'] }}" style="--i:{{ $i++ }};background:{{ $s['color'] ?? 'transparent' }}"
                                             @if ($s['order']) title="{{ $s['id'] }} · {{ $s['order'] }} · {{ $s['customer'] }} · {{ __('dayanacaq') }} {{ $s['stop'] }} · {{ $fmt($s['kg']) }} {{ __('kq') }}{{ $s['m3'] > 0 ? ' · '.$fmt($s['m3'], 2).' m³' : '' }}" @endif>
                                            @if ($s['order'])<b>{{ $s['id'] }}</b><span>D{{ $s['stop'] }}</span>@endif
                                        </div>
                                    @endforeach
                                </div>
                            @endforeach
                        </div>
                    </div>

                    <div class="qsl-axles">
                        @foreach ($plan['axles'] as $a)
                            <div class="qsl-axle">
                                @if ($a['key'] === 'cg')
                                    <strong>{{ $a['pct'] }}%</strong>
                                    <div class="qsl-bar" style="position:relative;overflow:visible"><span class="is-{{ $a['level'] }}" style="position:absolute;left:calc({{ $a['pct'] }}% - 5px);width:10px;height:10px;top:-2px;border-radius:50%"></span></div>
                                    {{ $axleLabel['cg'] }}<div class="qsl-muted">{{ __('önə ← · → qapıya') }}</div>
                                @else
                                    <strong>{{ $a['pct'] }}%</strong>
                                    <div class="qsl-bar"><span class="is-{{ $a['level'] }}" style="width:{{ min(100, $a['pct']) }}%"></span></div>
                                    {{ $axleLabel[$a['key']] }}<div class="qsl-muted">{{ $fmt($a['kg']) }} / {{ $fmt($a['limit']) }} {{ __('kq') }} · {{ $axleNote[$a['level']] }}</div>
                                @endif
                            </div>
                        @endforeach
                    </div>
                    <div class="qsl-muted" style="font-size:11px;text-align:right">{{ __('Ox yükləri təxminidir (boş çəki = yük həddi qəbul edilir).') }}</div>

                    @if ($plan['overweight'] || $plan['overflow'])
                        <div class="qsl-alert" role="alert">
                            @if ($plan['overweight'])<div><b>{{ __('Yük həddi aşılır.') }}</b> {{ __('Ümumi çəki maşının yük həddindən çoxdur.') }}</div>@endif
                            @if ($plan['overflow'])<div><b>{{ __('Yer çatmır:') }}</b> {{ implode(', ', $plan['overflow']) }}</div>@endif
                        </div>
                    @endif
                </div>

                <div class="qsl-card" style="padding:18px 20px;display:flex;flex-direction:column;gap:10px">
                    <div style="display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:8px">
                        <h2 class="qsl-h">{{ __('Yuxarıdan görünüş (döşəmə)') }}</h2>
                        <div class="qsl-legend">
                            <span><i style="background:#e9c9a0;border:1px solid #b08850"></i>{{ __('Yüklənib') }}</span>
                            <span><i style="background:#f5e6c8;border:1px dashed #b08850"></i>{{ __('Rampada / gözləyir') }}</span>
                            <span><i style="background:#fff;border:1px dashed #cbd5e1"></i>{{ __('Boş') }}</span>
                        </div>
                    </div>
                    <div class="qsl-top-num" style="grid-template-columns:repeat({{ $plan['cols'] }},minmax(0,1fr))">
                        @for ($c = 1; $c <= $plan['cols']; $c++)<span>{{ $c }}</span>@endfor
                    </div>
                    <div class="qsl-top">
                        <div class="qsl-top-cab" aria-hidden="true">
                            <svg viewBox="0 0 100 120" preserveAspectRatio="none"><rect x="8" y="8" width="84" height="104" rx="18" fill="#f1f5f9" stroke="#94a3b8" stroke-width="3"/><rect x="58" y="22" width="26" height="76" rx="6" fill="#cbd5e1"/><rect x="22" y="36" width="26" height="48" rx="4" fill="#e2e8f0"/></svg>
                        </div>
                        <div class="qsl-top-bed" style="grid-template-columns:repeat({{ $plan['cols'] }},minmax(0,1fr));grid-template-rows:repeat({{ $plan['rows'] }},minmax(0,1fr))">
                            @foreach ($plan['slots'] as $s)
                                <div class="qsl-cell is-{{ $s['state'] }}" style="grid-row:{{ $s['row'] + 1 }};grid-column:{{ $s['col'] }};{{ $s['color'] && $s['state'] !== 'gone' ? 'background:'.$s['color'] : '' }}"
                                     title="{{ $s['order'] ? $s['id'].' · '.$s['order'].' · '.$s['customer'] : $s['id'].' · '.__('Boş') }}">
                                    {{ $s['order'] ? $s['id'] : '' }}
                                </div>
                            @endforeach
                        </div>
                    </div>
                    <div class="qsl-top-num" style="grid-template-columns:1fr;margin-left:13%;text-align:left">
                        <span>{{ __('Sıralar') }}: {{ implode(', ', array_map(fn ($r) => chr(65 + $r), range(0, $plan['rows'] - 1))) }} · {{ __('kabinədən qapıya doğru') }}</span>
                    </div>
                </div>

                <div class="qsl-card" style="padding:16px 20px">
                    <div class="qsl-timeline">
                        <div class="qsl-ms" style="flex:1.2">
                            <span class="qsl-avatar" style="width:40px;height:40px">{{ \Illuminate\Support\Str::of($trip->driver?->name ?? '?')->explode(' ')->map(fn ($p) => mb_substr($p, 0, 1))->take(2)->implode('') }}</span>
                            <span><small>{{ __('Sürücü və dispetç') }}</small><b>{{ $trip->driver?->name ?? __('Təyin edilməyib') }}</b></span>
                        </div>
                        @php
                            $pickState = $pick?->picked_at || in_array($pick?->status, ['picked', 'loaded'], true) ? 'done' : ($pick ? 'active' : 'todo');
                            $loadState = $pick?->loaded_at || $trip->status === \App\Enums\TripStatus::InProgress ? 'done' : ($plan['counts']['loaded'] + $plan['counts']['staged'] > 0 ? 'active' : 'todo');
                            $departState = $trip->started_at ? 'done' : ($loadState === 'done' ? 'active' : 'todo');
                        @endphp
                        <div class="qsl-ms is-{{ $pickState }}">
                            <span class="qsl-ms-icon"><x-filament::icon icon="heroicon-o-clipboard-document-check" style="width:18px;height:18px" /></span>
                            <span><small>{{ __('Yığım') }}</small><b>{{ $pick?->picked_at?->format('H:i') ?? ($pick ? __('davam edir') : __('başlamayıb')) }}</b></span>
                        </div>
                        <div class="qsl-ms is-{{ $loadState }}">
                            <span class="qsl-ms-icon"><x-filament::icon icon="heroicon-o-truck" style="width:18px;height:18px" /></span>
                            <span><small>{{ __('Yükləmə') }}</small><b>{{ $pick?->loaded_at?->format('H:i') ?? ($loadState === 'done' ? __('tamamlanıb') : $loadedPct.'%') }}</b></span>
                        </div>
                        <div class="qsl-ms is-{{ $departState }}">
                            <span class="qsl-ms-icon"><x-filament::icon icon="heroicon-o-clock" style="width:18px;height:18px" /></span>
                            <span><small>{{ $trip->started_at ? __('Çıxış') : __('Planlı çıxış') }}</small><b>{{ ($trip->started_at ?? $trip->planned_start_at)?->format('H:i') ?? '—' }}</b></span>
                        </div>
                        <div class="qsl-ms">
                            <span class="qsl-ms-icon"><x-filament::icon icon="heroicon-o-map-pin" style="width:18px;height:18px" /></span>
                            <span style="min-width:0"><small>{{ __('Marşrut') }} · {{ $trip->stops_count }} {{ __('dayanacaq') }}</small>
                                <b style="display:block;white-space:nowrap;overflow:hidden;text-overflow:ellipsis">{{ $trip->warehouse?->name ?? '—' }} → {{ $lastStop?->customer?->name ?? '—' }}</b></span>
                        </div>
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
                <div style="display:flex;flex-direction:column;gap:8px;padding:0 14px 14px;max-height:760px;overflow-y:auto">
                    @forelse ($this->manifest($plan) as $o)
                        <div class="qsl-mcard" wire:key="ord-{{ $o['id'] }}">
                            <span class="qsl-box-ic" style="background:{{ $o['state'] === 'gone' ? '#f3f4f6' : $o['color'] }}">
                                <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="#7c4a14" stroke-width="1.7" aria-hidden="true"><path d="M3 8 12 3l9 5v8l-9 5-9-5z"/><path d="M3 8l9 5 9-5M12 13v8"/></svg>
                            </span>
                            <span style="flex:1;min-width:0">
                                <span style="display:flex;justify-content:space-between;gap:6px;align-items:center">
                                    <span class="qsl-mono" style="font-size:13px">{{ $o['number'] }}</span>
                                    <span class="qsl-chip {{ $stateChip[$o['state']][0] }}" style="font-size:11px;padding:2px 7px">{{ $stateChip[$o['state']][1] }}</span>
                                </span>
                                <span class="qsl-muted" style="display:block;font-size:12px;white-space:nowrap;overflow:hidden;text-overflow:ellipsis">
                                    D{{ $o['stop'] }} · {{ $o['customer'] }}@if ($o['is_return']) · {{ __('İadə') }}@endif</span>
                                <span style="display:block;font-size:12px;margin-top:2px">
                                    {{ $o['pallets'] }} {{ __('palet') }} · {{ $fmt($o['kg']) }} {{ __('kq') }}@if ($o['slots']) · <span style="color:var(--qsl-blue-ink);font-weight:600">{{ implode(', ', $o['slots']) }}</span>@endif</span>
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
