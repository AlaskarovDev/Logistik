<x-filament-panels::page>
    @php
        $trip = $this->trip();
        $plan = $this->plan($trip);
        $trips = $this->trips();
        $stateLabels = [
            'loaded' => __('Yüklənib'),
            'picked' => __('Yığılıb, rampada'),
            'planned' => __('Planlaşdırılıb'),
            'gone' => __('Təhvil verilib'),
        ];
        $sectionLabels = ['front' => __('Ön hissə'), 'middle' => __('Orta hissə'), 'back' => __('Arxa hissə (qapı)')];
        $sectionNotes = ['front' => __('Son dayanacaqların yükü'), 'middle' => __('Ağırlıq mərkəzi'), 'back' => __('İlk təhvil, qapıya yaxın')];
    @endphp

    <div style="display:flex;flex-wrap:wrap;gap:12px;align-items:end">
        <label style="display:flex;flex-direction:column;gap:4px;font-size:13px;min-width:320px">
            {{ __('Reys') }}
            <x-filament::input.wrapper>
                <x-filament::input.select wire:model.live="tripId">
                    @forelse ($trips as $t)
                        <option value="{{ $t->id }}">{{ $t->number }} · {{ $t->vehicle?->plate ?? '—' }} · {{ $t->driver?->name ?? '—' }} ({{ $t->planned_date->format('d.m') }})</option>
                    @empty
                        <option value="">{{ __('Bu gün və sabah üçün reys yoxdur') }}</option>
                    @endforelse
                    @if ($trip && ! $trips->contains('id', $trip->id))
                        <option value="{{ $trip->id }}">{{ $trip->number }}</option>
                    @endif
                </x-filament::input.select>
            </x-filament::input.wrapper>
        </label>
    </div>

    @if (! $trip || ! $plan)
        <div class="qsl-card" style="padding:28px;text-align:center" >
            <div class="qsl-muted">{{ __('Yükləmə planı üçün reys seçin.') }}</div>
        </div>
    @else
        <div class="qsl-load">
            <section class="qsl-load-main">
                <div class="qsl-card" style="padding:20px 22px;display:flex;flex-direction:column;gap:18px">
                    <div style="display:flex;flex-wrap:wrap;justify-content:space-between;gap:12px;align-items:flex-start">
                        <div>
                            <h2 style="margin:0;font-size:22px;font-weight:700;letter-spacing:-.02em">
                                <span class="qsl-mono">{{ $trip->vehicle?->plate ?? '—' }}</span> · {{ __('Yükləmə planı') }}
                            </h2>
                            <div style="display:flex;flex-wrap:wrap;gap:8px;margin-top:8px">
                                <x-filament::badge :color="$trip->status->getColor()">{{ $trip->status->getLabel() }}</x-filament::badge>
                                <span class="qsl-chip qsl-chip-idle">{{ __('Reys') }} {{ $trip->number }}</span>
                                @if ($trip->planned_start_at)
                                    <span class="qsl-chip qsl-chip-idle">{{ __('Çıxış') }} {{ $trip->planned_start_at->format('H:i') }}</span>
                                @endif
                            </div>
                        </div>
                        <div style="display:flex;gap:10px;align-items:center">
                            <span class="qsl-avatar">{{ \Illuminate\Support\Str::of($trip->driver?->name ?? '?')->explode(' ')->map(fn ($p) => mb_substr($p, 0, 1))->take(2)->implode('') }}</span>
                            <div>
                                <div style="font-weight:600;font-size:14px">{{ $trip->driver?->name ?? __('Sürücü təyin edilməyib') }}</div>
                                <div class="qsl-muted" style="font-size:12px">{{ $trip->warehouse?->name }} · {{ $trip->stops_count }} {{ __('dayanacaq') }}</div>
                            </div>
                        </div>
                    </div>

                    <div style="display:flex;flex-wrap:wrap;justify-content:space-between;gap:10px;align-items:center">
                        <div class="qsl-muted" style="font-size:13px">
                            {{ __('LIFO: son dayanacağın yükü önə, ilk dayanacağınkı qapıya yaxın qoyulur.') }}
                        </div>
                        <div class="qsl-legend">
                            <span><i style="background:#dbeafe;border:1px solid #93c5fd"></i>{{ __('Yüklənib') }}</span>
                            <span><i style="background:#ecfdf5;border:1px solid #6ee7b7"></i>{{ __('Rampada') }}</span>
                            <span><i style="background:#fff7ed;border:1px dashed #ea8a1a"></i>{{ __('Planlaşdırılıb') }}</span>
                            <span><i style="background:#fff;border:1px dashed #cbd5e1"></i>{{ __('Boş') }}</span>
                        </div>
                    </div>

                    <div class="qsl-truck" role="img" aria-label="{{ __('Maşının yandan görünüşü, :n palet yeri', ['n' => $plan['pallets']]) }}">
                        <svg viewBox="0 0 1000 270" aria-hidden="true">
                            <rect x="205" y="14" width="785" height="186" rx="6" fill="#f8fafc" stroke="#cbd5e1" stroke-width="2"/>
                            <path d="M30 200 V95 C30 70 45 52 70 50 H150 C170 50 182 62 186 80 L196 120 V200Z" fill="#f1f5f9" stroke="#94a3b8" stroke-width="2"/>
                            <path d="M60 70 H140 L156 118 H52 V80 C52 74 55 70 60 70Z" fill="#cbd5e1"/>
                            <rect x="24" y="185" width="176" height="18" rx="4" fill="#334155"/>
                            <rect x="196" y="196" width="796" height="12" rx="3" fill="#475569"/>
                            <g fill="#111827"><circle cx="100" cy="222" r="30"/><circle cx="720" cy="222" r="30"/><circle cx="800" cy="222" r="30"/><circle cx="880" cy="222" r="30"/></g>
                            <g fill="#9ca3af"><circle cx="100" cy="222" r="12"/><circle cx="720" cy="222" r="12"/><circle cx="800" cy="222" r="12"/><circle cx="880" cy="222" r="12"/></g>
                        </svg>
                        <div class="qsl-slots" style="grid-template-columns:repeat({{ $plan['cols'] }},minmax(0,1fr));grid-template-rows:repeat({{ $plan['rows'] }},minmax(0,1fr))">
                            @foreach ($plan['slots'] as $slot)
                                <div class="qsl-slot is-{{ $slot['state'] }}" style="grid-row:{{ $slot['row'] + 1 }};grid-column:{{ $slot['col'] }}"
                                     title="{{ $slot['order'] ? $slot['order'].' · '.__('dayanacaq').' '.$slot['stop'] : __('Boş') }}">
                                    <b><span>{{ $slot['id'] }}</span>@if ($slot['stop'])<span>D{{ $slot['stop'] }}</span>@endif</b>
                                    <span>{{ $slot['order'] ?? __('Boş') }}</span>
                                </div>
                            @endforeach
                        </div>
                    </div>

                    <div class="qsl-specs">
                        <div>{{ __('Maşın') }}<strong>{{ trim(($trip->vehicle?->brand ?? '').' '.($trip->vehicle?->model ?? '')) ?: ($trip->vehicle?->type?->getLabel() ?? '—') }}</strong></div>
                        <div>{{ __('Palet yeri') }}<strong>{{ $plan['pallets'] }}</strong></div>
                        <div>{{ __('Yük / hədd') }}<strong>{{ number_format($plan['weight_kg'], 0, '.', ' ') }} / {{ $plan['capacity_kg'] > 0 ? number_format($plan['capacity_kg'], 0, '.', ' ') : '—' }} {{ __('kq') }}</strong></div>
                        <div>{{ __('Sifariş') }}<strong>{{ count($plan['orders']) }}</strong></div>
                        <div>
                            <div style="display:flex;justify-content:space-between"><span>{{ __('Doluluq') }}</span><strong style="font-size:18px">{{ $plan['fill'] }}%</strong></div>
                            <div class="qsl-bar" style="margin-top:6px"><span style="width:{{ min(100, $plan['fill']) }}%"></span></div>
                        </div>
                    </div>

                    @if ($plan['overweight'] || $plan['overflow'])
                        <div class="qsl-alert" role="alert">
                            @if ($plan['overweight'])
                                <div><b>{{ __('Yük həddi aşılır.') }}</b> {{ __('Ümumi çəki maşının yük həddindən çoxdur.') }}</div>
                            @endif
                            @if ($plan['overflow'])
                                <div><b>{{ __('Yer çatmır:') }}</b> {{ implode(', ', $plan['overflow']) }}</div>
                            @endif
                        </div>
                    @endif
                </div>

                <div class="qsl-sections">
                    @foreach ($plan['sections'] as $sec)
                        @continue($sec['total'] === 0)
                        <div class="qsl-card" style="padding:16px 18px">
                            <div class="qsl-muted" style="display:flex;justify-content:space-between;font-size:13px">
                                <span>{{ $sectionLabels[$sec['key']] }}</span><span>{{ $sec['used'] }} / {{ $sec['total'] }} {{ __('palet') }}</span>
                            </div>
                            <div style="font-size:26px;font-weight:700;margin:6px 0 8px">{{ $sec['pct'] }}%</div>
                            <div class="qsl-bar"><span style="width:{{ $sec['pct'] }}%"></span></div>
                            <div class="qsl-muted" style="font-size:12px;margin-top:8px">{{ $sectionNotes[$sec['key']] }}</div>
                        </div>
                    @endforeach
                </div>
            </section>

            <aside class="qsl-load-side">
                <div class="qsl-card" style="overflow:hidden">
                    <div style="display:flex;justify-content:space-between;align-items:center;padding:14px 16px;border-bottom:1px solid var(--qsl-line-soft)">
                        <h3 class="qsl-h">{{ __('Sifarişlər (yükləmə sırası)') }}</h3>
                        @php $waiting = collect($plan['orders'])->whereIn('state', ['planned', 'picked'])->count(); @endphp
                        @if ($waiting)
                            <span class="qsl-chip qsl-chip-late">{{ $waiting }} {{ __('gözləyir') }}</span>
                        @endif
                    </div>
                    <div style="max-height:520px;overflow-y:auto">
                        @forelse ($plan['orders'] as $o)
                            <div class="qsl-order-row">
                                <span style="width:34px;height:34px;border-radius:8px;background:{{ $o['is_return'] ? '#ffedd5' : '#fef3c7' }};display:grid;place-items:center;flex:none;font-size:12px;font-weight:700;color:#92400e">D{{ $o['stop'] }}</span>
                                <div style="flex:1;min-width:0">
                                    <div class="qsl-mono" style="font-size:13px">{{ $o['number'] }} @if ($o['is_return'])<span class="qsl-chip qsl-chip-late" style="margin-left:4px">{{ __('İadə') }}</span>@endif</div>
                                    <div class="qsl-muted" style="font-size:12px;white-space:nowrap;overflow:hidden;text-overflow:ellipsis">{{ $o['customer'] }} · {{ number_format($o['kg'], 0, '.', ' ') }} {{ __('kq') }}</div>
                                </div>
                                <div style="text-align:right;font-size:12px">
                                    <div style="font-weight:700;color:var(--qsl-blue-ink)">{{ $o['slots'] ? implode(', ', $o['slots']) : '—' }}</div>
                                    <div class="qsl-muted">{{ $stateLabels[$o['state']] }}</div>
                                </div>
                            </div>
                        @empty
                            <div class="qsl-muted" style="padding:16px">{{ __('Reysdə sifariş yoxdur.') }}</div>
                        @endforelse
                    </div>
                </div>

                <div class="qsl-card" style="padding:16px;display:flex;flex-direction:column;gap:10px">
                    <h3 class="qsl-h">{{ __('Yükləmə vərəqi') }}</h3>
                    <div class="qsl-muted" style="font-size:13px;line-height:1.5">{{ __('Anbardar yükləməni skanerlə təsdiqlədikcə xanalar avtomatik "Yüklənib" olur. Kağız vərəq LIFO sırası ilə çap olunur.') }}</div>
                    <div style="display:flex;flex-wrap:wrap;gap:8px">
                        <a class="qsl-btn qsl-btn-primary" href="{{ route('trips.print', ['trip' => $trip, 'kind' => 'loading']) }}" target="_blank" rel="noopener">{{ __('Vərəqi çap et') }}</a>
                        <a class="qsl-btn" href="{{ \App\Filament\App\Resources\Trips\TripResource::getUrl('view', ['record' => $trip]) }}">{{ __('Reysi aç') }}</a>
                    </div>
                </div>
            </aside>
        </div>
    @endif
</x-filament-panels::page>
