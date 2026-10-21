<x-filament-panels::page>
    @php extract($this->viewData()); @endphp
    <style>
        .qsl-fleet-table { width: 100%; border-collapse: collapse; font-size: 13px; }
        .qsl-fleet-table th, .qsl-fleet-table td { padding: 6px 8px; border-bottom: 1px solid rgba(127,127,127,.18); text-align: left; }
        .qsl-fleet-table th { font-weight: 600; opacity: .75; }
        .qsl-fleet-table td.num, .qsl-fleet-table th.num { text-align: right; white-space: nowrap; }
    </style>

    <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(170px,1fr));gap:12px">
        @foreach ($stats as $stat)
            <x-filament::section>
                <div style="font-size:12px;opacity:.7">{{ $stat['label'] }}</div>
                <div style="font-size:28px;font-weight:700;color:{{ $stat['color'] }}">{{ $stat['value'] }}</div>
            </x-filament::section>
        @endforeach
    </div>

    <x-filament::section>
        <x-slot name="heading">{{ __('Yanacaq sərfi (tam bak metodu)') }}</x-slot>
        <x-slot name="afterHeader">
            <x-filament::input.wrapper>
                <x-filament::input type="month" wire:model.live="month" />
            </x-filament::input.wrapper>
        </x-slot>
        <div style="overflow-x:auto">
            <table class="qsl-fleet-table">
                <thead>
                <tr>
                    <th>{{ __('Maşın') }}</th>
                    <th class="num">{{ __('Məsafə, km') }}</th>
                    <th class="num">{{ __('Litr') }}</th>
                    <th class="num">{{ __('l/100 km') }}</th>
                    <th class="num">{{ __('Norma') }}</th>
                    <th class="num">{{ __('Kənarlaşma') }}</th>
                    <th class="num">{{ __('Xərc') }}</th>
                    <th class="num">{{ __('Xərc/km') }}</th>
                </tr>
                </thead>
                <tbody>
                @forelse ($consumption as $row)
                    @php $s = $row['stats']; $bad = $s['deviation_pct'] !== null && $s['deviation_pct'] > 10; @endphp
                    <tr>
                        <td><b>{{ $row['vehicle']->plate }}</b> <span style="opacity:.6">{{ $row['vehicle']->name }}</span></td>
                        <td class="num">{{ number_format($s['distance_km']) }}</td>
                        <td class="num">{{ number_format($s['liters'], 1) }}</td>
                        <td class="num">{{ $s['l100'] !== null ? number_format($s['l100'], 2) : '—' }}</td>
                        <td class="num">{{ $s['norm'] !== null ? number_format($s['norm'], 2) : '—' }}</td>
                        <td class="num" style="color:{{ $bad ? '#dc2626' : 'inherit' }};font-weight:{{ $bad ? '700' : '400' }}">
                            {{ $s['deviation_pct'] !== null ? ($s['deviation_pct'] > 0 ? '+' : '').$s['deviation_pct'].'%' : '—' }}
                        </td>
                        <td class="num">{{ number_format($s['amount'], 2) }}</td>
                        <td class="num">{{ $s['cost_per_km'] !== null ? number_format($s['cost_per_km'], 3) : '—' }}</td>
                    </tr>
                @empty
                    <tr><td colspan="8" style="opacity:.6">{{ __('Aktiv maşın yoxdur.') }}</td></tr>
                @endforelse
                </tbody>
            </table>
        </div>
    </x-filament::section>

    <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(320px,1fr));gap:16px">
        <x-filament::section>
            <x-slot name="heading">{{ __('Bitən sənədlər (30 gün)') }}</x-slot>
            <table class="qsl-fleet-table">
                @forelse ($expiring as $doc)
                    <tr>
                        <td>{{ $doc['subject'] }}</td>
                        <td>{{ $doc['type'] }}</td>
                        <td class="num" style="color:{{ $doc['days_left'] < 0 ? '#dc2626' : '#d97706' }}">
                            {{ $doc['expires_at']->format('d.m.Y') }}
                            ({{ $doc['days_left'] < 0 ? __('vaxtı keçib') : __(':n gün', ['n' => $doc['days_left']]) }})
                        </td>
                    </tr>
                @empty
                    <tr><td style="opacity:.6">{{ __('Yaxın 30 gündə bitən sənəd yoxdur.') }}</td></tr>
                @endforelse
            </table>
        </x-filament::section>

        <x-filament::section>
            <x-slot name="heading">{{ __('Vaxtı çatan servislər') }}</x-slot>
            <table class="qsl-fleet-table">
                @forelse ($due as $schedule)
                    <tr>
                        <td><b>{{ $schedule->vehicle?->plate }}</b></td>
                        <td>{{ $schedule->name }}</td>
                        <td class="num" style="color:#d97706">
                            {{ collect([$schedule->nextDueKm() !== null ? number_format($schedule->nextDueKm()).' km' : null, $schedule->nextDueDate()?->format('d.m.Y')])->filter()->implode(' / ') }}
                        </td>
                    </tr>
                @empty
                    <tr><td style="opacity:.6">{{ __('Vaxtı çatan servis yoxdur.') }}</td></tr>
                @endforelse
            </table>
        </x-filament::section>
    </div>
</x-filament-panels::page>
