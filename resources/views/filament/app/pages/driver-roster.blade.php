<x-filament-panels::page>
    @php
        $all = $this->rows();
        $rows = $this->visibleRows($all);
        $counts = $all->countBy('state');
        $stopsDone = $all->sum('done');
        $stopsTotal = $all->sum('total');
        $online = $all->where('online', true)->count();
        $tabs = [
            'all' => [__('Hamısı'), $all->count()],
            'go' => [__('Yolda'), $counts['go'] ?? 0],
            'late' => [__('Gecikir'), $counts['late'] ?? 0],
            'ready' => [__('Hazır'), $counts['ready'] ?? 0],
            'idle' => [__('Boşda'), $counts['idle'] ?? 0],
            'off' => [__('İşdə deyil'), $counts['off'] ?? 0],
        ];
        $chip = ['go' => 'qsl-chip-go', 'late' => 'qsl-chip-late', 'ready' => 'qsl-chip-ready', 'idle' => 'qsl-chip-idle', 'off' => 'qsl-chip-idle'];
        $palette = [['#dbeafe', '#1e40af'], ['#ede9fe', '#5b21b6'], ['#fce7f3', '#9d174d'], ['#fef3c7', '#92400e'], ['#dcfce7', '#166534'], ['#ccfbf1', '#115e59']];
    @endphp
    <div wire:poll.30s></div>

    <div class="qsl-kpis">
        <div class="qsl-card qsl-kpi"><span class="qsl-muted" style="font-size:13px">{{ __('Yolda') }}</span><b>{{ ($counts['go'] ?? 0) + ($counts['late'] ?? 0) }} <small>/ {{ $all->count() }}</small></b></div>
        <div class="qsl-card qsl-kpi"><span class="qsl-muted" style="font-size:13px">{{ __('Bağlanmış dayanacaq') }}</span><b>{{ $stopsDone }} <small>/ {{ $stopsTotal }}</small></b></div>
        <div class="qsl-card qsl-kpi"><span class="qsl-muted" style="font-size:13px">{{ __('Gecikən reys') }}</span><b style="{{ ($counts['late'] ?? 0) ? 'color:#c2410c' : '' }}">{{ $counts['late'] ?? 0 }}</b></div>
        <div class="qsl-card qsl-kpi"><span class="qsl-muted" style="font-size:13px">{{ __('Onlayn sürücü') }}</span><b>{{ $online }} <small>/ {{ $all->count() }}</small></b></div>
    </div>

    <div class="qsl-card" style="overflow:hidden">
        <div style="display:flex;flex-wrap:wrap;justify-content:space-between;gap:12px;padding:14px 16px;border-bottom:1px solid var(--qsl-line)">
            <div class="qsl-tabs" role="group" aria-label="{{ __('Status filtri') }}">
                @foreach ($tabs as $key => [$label, $n])
                    <button type="button" class="qsl-tab" wire:click="setFilter('{{ $key }}')" aria-pressed="{{ $this->filter === $key ? 'true' : 'false' }}">{{ $label }} {{ $n }}</button>
                @endforeach
            </div>
            <label class="qsl-search" style="min-width:260px">
                <x-filament::icon icon="heroicon-o-magnifying-glass" style="width:16px;height:16px" />
                <input type="search" wire:model.live.debounce.300ms="search" placeholder="{{ __('Sürücü, maşın, reys axtar') }}" aria-label="{{ __('Axtar') }}">
            </label>
        </div>
        <div class="qsl-table-wrap">
            <table class="qsl-table">
                <thead><tr>
                    <th scope="col" style="width:22%">{{ __('Sürücü') }}</th>
                    <th scope="col" style="width:14%">{{ __('Maşın') }}</th>
                    <th scope="col" style="width:10%">{{ __('Status') }}</th>
                    <th scope="col" style="width:8%">{{ __('Sürət') }}</th>
                    <th scope="col" style="width:13%">{{ __('Yük') }}</th>
                    <th scope="col" style="width:15%">{{ __('Dayanacaqlar') }}</th>
                    <th scope="col" style="width:18%"><span class="qsl-sr">{{ __('Əməliyyatlar') }}</span></th>
                </tr></thead>
                <tbody>
                    @forelse ($rows as $i => $r)
                        @php
                            [$bg, $fg] = $palette[$r['driver']->id % count($palette)];
                            $initials = \Illuminate\Support\Str::of($r['driver']->name)->explode(' ')->map(fn ($p) => mb_substr($p, 0, 1))->take(2)->implode('');
                            $pct = $r['total'] ? round($r['done'] / $r['total'] * 100) : 0;
                        @endphp
                        <tr wire:key="driver-{{ $r['driver']->id }}">
                            <th scope="row">
                                <div style="display:flex;gap:10px;align-items:center">
                                    <span class="qsl-avatar" style="background:{{ $bg }};color:{{ $fg }};position:relative">{{ $initials }}
                                        <span title="{{ $r['online'] ? __('Onlayn') : __('Oflayn') }}" style="position:absolute;right:-1px;bottom:-1px;width:10px;height:10px;border-radius:50%;border:2px solid var(--qsl-card);background:{{ $r['online'] ? '#16a34a' : '#9ca3af' }}"></span>
                                    </span>
                                    <div style="min-width:0">
                                        <div style="font-weight:600">{{ $r['driver']->name }}</div>
                                        <div class="qsl-muted" style="font-size:12px">{{ $r['driver']->code }}@if ($r['battery'] !== null) · {{ __('batareya') }} {{ $r['battery'] }}%@endif</div>
                                    </div>
                                </div>
                            </th>
                            <td>
                                @if ($r['vehicle'])
                                    <div class="qsl-mono" style="font-size:13px">{{ $r['vehicle']->plate }}</div>
                                    <div class="qsl-muted" style="font-size:12px">{{ trim($r['vehicle']->brand.' '.$r['vehicle']->model) ?: $r['vehicle']->type?->getLabel() }}</div>
                                @else
                                    <span class="qsl-muted">—</span>
                                @endif
                            </td>
                            <td><span class="qsl-chip {{ $chip[$r['state']] }}">{{ \App\Filament\App\Pages\DriverRoster::stateLabel($r['state']) }}</span></td>
                            <td style="font-weight:600">{{ $r['speed'] !== null ? round($r['speed']).' '.__('km/s') : '—' }}</td>
                            <td>
                                @if ($r['load_pct'] !== null)
                                    <div style="font-size:13px;font-weight:600">{{ number_format($r['load_kg'], 0, '.', ' ') }} {{ __('kq') }} <span class="qsl-muted" style="font-weight:500">· {{ $r['load_pct'] }}%</span></div>
                                    <div class="qsl-bar" style="margin-top:5px"><span style="width:{{ $r['load_pct'] }}%"></span></div>
                                @else
                                    <span class="qsl-muted">—</span>
                                @endif
                            </td>
                            <td>
                                @if ($r['total'])
                                    <div style="font-size:13px;font-weight:600">{{ $r['done'] }} / {{ $r['total'] }}
                                        @if ($r['next']?->eta_at)<span class="qsl-muted" style="font-weight:500">· {{ __('növbəti') }} {{ $r['next']->eta_at->format('H:i') }}</span>@endif
                                    </div>
                                    <div class="qsl-bar" style="margin-top:5px"><span class="{{ $r['state'] === 'late' ? 'is-late' : '' }}" style="width:{{ $pct }}%"></span></div>
                                @else
                                    <span class="qsl-muted">{{ $r['driver']->absenceOn(today())?->describe() ?? __('Bu gün reys yoxdur') }}</span>
                                @endif
                            </td>
                            <td style="text-align:right">
                                @if ($r['trip'])
                                    <div style="display:inline-flex;gap:6px">
                                        <a class="qsl-btn" href="{{ \App\Filament\App\Pages\LoadPlanBoard::getUrl(['trip' => $r['trip']->id]) }}">{{ __('Yükləmə') }}</a>
                                        <a class="qsl-btn" href="{{ \App\Filament\App\Resources\Trips\TripResource::getUrl('view', ['record' => $r['trip']]) }}">{{ __('Reys') }} {{ $r['trip']->number }}</a>
                                    </div>
                                @endif
                            </td>
                        </tr>
                    @empty
                        <tr><td colspan="7" class="qsl-muted" style="text-align:center;padding:28px">{{ __('Uyğun sürücü tapılmadı.') }}</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </div>
</x-filament-panels::page>
