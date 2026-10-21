<x-filament-panels::page>
    @php
        $drivers = $this->driverPerformance();
        $issues = $this->customerIssues();
        $plan = $this->planVsActual();
        $pct = fn ($v) => $v === null ? '—' : number_format($v, 1).'%';
    @endphp
    <style>
        .qsl-t { width:100%; border-collapse:collapse; font-size:13px; }
        .qsl-t th, .qsl-t td { padding:6px 8px; border-bottom:1px solid rgba(127,127,127,.18); text-align:left; }
        .qsl-t th { font-weight:600; opacity:.75; font-size:12px; }
        .qsl-t td.n, .qsl-t th.n { text-align:right; white-space:nowrap; }
    </style>

    <div style="display:flex;flex-wrap:wrap;gap:12px;align-items:end">
        <label style="display:flex;flex-direction:column;gap:4px;font-size:13px">{{ __('Başlanğıc') }}
            <x-filament::input.wrapper><x-filament::input type="date" wire:model.live="from" /></x-filament::input.wrapper>
        </label>
        <label style="display:flex;flex-direction:column;gap:4px;font-size:13px">{{ __('Son') }}
            <x-filament::input.wrapper><x-filament::input type="date" wire:model.live="until" /></x-filament::input.wrapper>
        </label>
        <x-filament::button color="gray" icon="heroicon-o-arrow-down-tray" wire:click="exportDrivers">{{ __('Excel (sürücülər)') }}</x-filament::button>
    </div>

    <x-filament::section>
        <x-slot name="heading">{{ __('Sürücü performansı') }}</x-slot>
        <div style="overflow-x:auto">
            <table class="qsl-t">
                <thead><tr>
                    <th>{{ __('Sürücü') }}</th><th class="n">{{ __('Reys') }}</th><th class="n">{{ __('Dayanacaq') }}</th>
                    <th class="n">{{ __('Çatdırılıb') }}</th><th class="n">{{ __('Qismən') }}</th><th class="n">{{ __('Çatdırılmayıb') }}</th>
                    <th class="n">{{ __('Vaxtında') }}</th><th class="n">{{ __('Orta dəq') }}</th><th class="n">{{ __('Zonadan kənar') }}</th><th class="n">{{ __('Plan km') }}</th>
                </tr></thead>
                <tbody>
                @forelse ($drivers as $r)
                    <tr>
                        <td>{{ $r['driver'] }}</td><td class="n">{{ $r['trips'] }}</td><td class="n">{{ $r['stops'] }}</td>
                        <td class="n" style="color:#16a34a">{{ $pct($r['delivered_pct']) }}</td>
                        <td class="n" style="color:#d97706">{{ $pct($r['partial_pct']) }}</td>
                        <td class="n" style="color:#dc2626">{{ $pct($r['failed_pct']) }}</td>
                        <td class="n">{{ $pct($r['on_time_pct']) }}</td>
                        <td class="n">{{ $r['avg_minutes'] ?? '—' }}</td>
                        <td class="n" style="{{ $r['outside_geofence'] ? 'color:#dc2626' : '' }}">{{ $r['outside_geofence'] }}</td>
                        <td class="n">{{ number_format($r['km'], 1) }}</td>
                    </tr>
                @empty
                    <tr><td colspan="10" style="opacity:.6">{{ __('Bu dövrdə reys yoxdur.') }}</td></tr>
                @endforelse
                </tbody>
            </table>
        </div>
    </x-filament::section>

    <x-filament::section>
        <x-slot name="heading">{{ __('Problemli müştərilər (top 20)') }}</x-slot>
        <table class="qsl-t">
            <thead><tr><th>{{ __('Müştəri') }}</th><th class="n">{{ __('Çatdırılmayıb') }}</th><th class="n">{{ __('Qismən') }}</th><th>{{ __('Əsas səbəb') }}</th></tr></thead>
            <tbody>
            @forelse ($issues as $r)
                <tr><td>{{ $r['code'] }} — {{ $r['customer'] }}</td><td class="n">{{ $r['failed'] }}</td><td class="n">{{ $r['partial'] }}</td><td>{{ $r['reason'] ?? '—' }}</td></tr>
            @empty
                <tr><td colspan="4" style="opacity:.6">{{ __('Problem qeydə alınmayıb.') }}</td></tr>
            @endforelse
            </tbody>
        </table>
    </x-filament::section>

    <x-filament::section collapsible>
        <x-slot name="heading">{{ __('Plan və fakt (reyslər)') }}</x-slot>
        <div style="overflow-x:auto">
            <table class="qsl-t">
                <thead><tr><th>{{ __('Reys') }}</th><th>{{ __('Tarix') }}</th><th>{{ __('Sürücü') }}</th><th>{{ __('Status') }}</th>
                    <th class="n">{{ __('Dayanacaq (plan / fakt)') }}</th><th class="n">{{ __('Plan bitmə') }}</th><th class="n">{{ __('Fakt bitmə') }}</th><th class="n">{{ __('Fərq, dəq') }}</th></tr></thead>
                <tbody>
                @forelse ($plan as $r)
                    <tr>
                        <td>{{ $r['number'] }}</td><td>{{ $r['date'] }}</td><td>{{ $r['driver'] ?? '—' }}</td><td>{{ $r['status'] }}</td>
                        <td class="n">{{ $r['planned_stops'] }} / {{ $r['done_stops'] }}</td>
                        <td class="n">{{ $r['planned_end'] ?? '—' }}</td><td class="n">{{ $r['completed'] ?? '—' }}</td>
                        <td class="n" style="{{ ($r['delay_min'] ?? 0) > 30 ? 'color:#dc2626' : '' }}">{{ $r['delay_min'] ?? '—' }}</td>
                    </tr>
                @empty
                    <tr><td colspan="8" style="opacity:.6">{{ __('Bu dövrdə reys yoxdur.') }}</td></tr>
                @endforelse
                </tbody>
            </table>
        </div>
    </x-filament::section>
</x-filament-panels::page>
