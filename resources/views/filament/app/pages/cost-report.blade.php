<x-filament-panels::page>
    @php
        $rows = $this->rows();
        $sum = $this->totals();
        $n = fn ($v, $d = 2) => $v === null ? '—' : number_format($v, $d, '.', ' ');
    @endphp
    <style>
        .qsl-t { width:100%; border-collapse:collapse; font-size:13px; }
        .qsl-t th, .qsl-t td { padding:7px 8px; border-bottom:1px solid rgba(127,127,127,.18); text-align:left; }
        .qsl-t th { font-weight:600; opacity:.75; font-size:12px; }
        .qsl-t td.n, .qsl-t th.n { text-align:right; white-space:nowrap; font-variant-numeric:tabular-nums; }
        .qsl-t tfoot td { font-weight:700; border-top:2px solid rgba(127,127,127,.35); }
    </style>

    <div style="display:flex;flex-wrap:wrap;gap:12px;align-items:end">
        <label style="display:flex;flex-direction:column;gap:4px;font-size:13px">{{ __('Başlanğıc') }}
            <x-filament::input.wrapper><x-filament::input type="date" wire:model.live="from" /></x-filament::input.wrapper>
        </label>
        <label style="display:flex;flex-direction:column;gap:4px;font-size:13px">{{ __('Son') }}
            <x-filament::input.wrapper><x-filament::input type="date" wire:model.live="until" /></x-filament::input.wrapper>
        </label>
        <label style="display:flex;flex-direction:column;gap:4px;font-size:13px">{{ __('Qruplaşdır') }}
            <x-filament::input.wrapper>
                <x-filament::input.select wire:model.live="groupBy">
                    @foreach ($this->groups() as $key => $label)<option value="{{ $key }}">{{ $label }}</option>@endforeach
                </x-filament::input.select>
            </x-filament::input.wrapper>
        </label>
        <x-filament::button color="gray" icon="heroicon-o-arrow-down-tray" wire:click="export">{{ __('Excel') }}</x-filament::button>
    </div>

    <x-filament::section>
        <x-slot name="description">{{ __('Mənfəət = çatdırılma haqqı − cəmi xərc. Ən çox 92 gün göstərilir. * — reys hələ bağlanmayıb, rəqəm plana görədir.') }}</x-slot>
        <div style="overflow-x:auto">
            <table class="qsl-t">
                <thead><tr>
                    <th>{{ $this->groups()[$groupBy] ?? __('Reys') }}</th>
                    @if ($groupBy !== 'trip')<th class="n">{{ __('Reys sayı') }}</th>@endif
                    <th class="n">{{ __('km') }}</th><th class="n">{{ __('Dayanacaq') }}</th>
                    <th class="n">{{ __('Yanacaq') }}</th><th class="n">{{ __('Maşın') }}</th><th class="n">{{ __('Sürücü') }}</th><th class="n">{{ __('Əlavə') }}</th>
                    <th class="n">{{ __('Cəmi xərc') }}</th><th class="n">{{ __('Çatdırılma haqqı') }}</th><th class="n">{{ __('Mənfəət') }}</th>
                    <th class="n">{{ __('1 dayanacaq') }}</th><th class="n">{{ __('Xərc / mal') }}</th>
                </tr></thead>
                <tbody>
                @forelse ($rows as $r)
                    <tr>
                        <td>
                            @if ($r['trip_id'])<a href="{{ \App\Filament\App\Resources\Trips\TripResource::getUrl('view', ['record' => $r['trip_id']]) }}" style="color:#2563eb">{{ $r['label'] }}</a>@else{{ $r['label'] }}@endif{{ $r['estimate'] ? ' *' : '' }}
                            @if ($r['note'])<div style="font-size:12px;opacity:.65">{{ $r['note'] }}</div>@endif
                            @if ($r['missing'])<div style="font-size:12px;color:#b45309">{{ __('Yoxdur: :m', ['m' => implode(', ', $r['missing'])]) }}</div>@endif
                        </td>
                        @if ($groupBy !== 'trip')<td class="n">{{ $r['trips'] }}</td>@endif
                        <td class="n">{{ $n($r['km'], 1) }}</td><td class="n">{{ $r['stops'] }}</td>
                        <td class="n">{{ $n($r['fuel']) }}</td><td class="n">{{ $n($r['vehicle']) }}</td><td class="n">{{ $n($r['driver']) }}</td><td class="n">{{ $n($r['expenses']) }}</td>
                        <td class="n"><strong>{{ $n($r['total']) }}</strong></td><td class="n">{{ $n($r['fees']) }}</td>
                        <td class="n" style="color:{{ $r['profit'] < 0 ? '#dc2626' : '#16a34a' }}">{{ $n($r['profit']) }}</td>
                        <td class="n">{{ $n($r['per_stop']) }}</td><td class="n">{{ $r['pct_of_goods'] === null ? '—' : $n($r['pct_of_goods']).'%' }}</td>
                    </tr>
                @empty
                    <tr><td colspan="13" style="opacity:.6">{{ __('Bu dövrdə reys yoxdur.') }}</td></tr>
                @endforelse
                </tbody>
                @if ($rows->isNotEmpty())
                    <tfoot><tr>
                        <td>{{ $sum['label'] }}</td>
                        @if ($groupBy !== 'trip')<td class="n">{{ $sum['trips'] }}</td>@endif
                        <td class="n">{{ $n($sum['km'], 1) }}</td><td class="n">{{ $sum['stops'] }}</td>
                        <td class="n">{{ $n($sum['fuel']) }}</td><td class="n">{{ $n($sum['vehicle']) }}</td><td class="n">{{ $n($sum['driver']) }}</td><td class="n">{{ $n($sum['expenses']) }}</td>
                        <td class="n">{{ $n($sum['total']) }}</td><td class="n">{{ $n($sum['fees']) }}</td><td class="n">{{ $n($sum['profit']) }}</td>
                        <td class="n">{{ $n($sum['per_stop']) }}</td><td class="n">{{ $sum['pct_of_goods'] === null ? '—' : $n($sum['pct_of_goods']).'%' }}</td>
                    </tr></tfoot>
                @endif
            </table>
        </div>
    </x-filament::section>
</x-filament-panels::page>
