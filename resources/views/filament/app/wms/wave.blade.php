<x-filament-panels::page>
    @php
        $groups = $this->groups();
        $num = fn ($v) => rtrim(rtrim(number_format($v, 3, '.', ''), '0'), '.');
        $labels = \App\Filament\App\Resources\Wms\PickLists\PickListResource::statusOptions();
    @endphp
    <style>
        .qsl-tbl { width: 100%; border-collapse: collapse; font-size: 13px; }
        .qsl-tbl th, .qsl-tbl td { padding: 6px 8px; border-bottom: 1px solid rgba(127,127,127,.18); text-align: left; vertical-align: top; }
        .qsl-tbl th { font-size: 12px; opacity: .75; font-weight: 600; }
        .qsl-num { text-align: right !important; white-space: nowrap; }
        .qsl-sub { opacity: .7; font-size: 12px; }
        .qsl-split { display: flex; flex-wrap: wrap; gap: 4px; }
        .qsl-part { border: 1px solid rgba(127,127,127,.3); border-radius: 6px; padding: 1px 6px; font-size: 12px; }
        @media print { .fi-header-actions, .qsl-noprint, .fi-sidebar, .fi-topbar { display: none !important; } }
    </style>
    <x-filament::section>
        <x-slot name="heading">{{ __('Reyslər') }}</x-slot>
        <div class="qsl-split">
            @foreach ($this->lists() as $list)
                <a class="qsl-part" style="padding:6px 10px" href="{{ \App\Filament\App\Resources\Wms\PickLists\PickListResource::getUrl('view', ['record' => $list]) }}">
                    <b>{{ $list->trip?->number ?? $list->number }}</b> · {{ $list->trip?->vehicle?->plate ?? '—' }} · {{ $list->trip?->planned_start_at?->format('H:i') ?? '—' }} · {{ $labels[$list->status] ?? $list->status }}
                </a>
            @endforeach
        </div>
    </x-filament::section>
    <x-filament::section>
        <x-slot name="heading">{{ __('Yığım (yol ardıcıllığı ilə)') }}</x-slot>
        <div style="overflow-x:auto">
        <table class="qsl-tbl">
            <thead><tr><th>{{ __('Yer') }}</th><th>{{ __('Məhsul') }}</th><th>{{ __('Partiya') }}</th><th class="qsl-num">{{ __('Yığılacaq') }}</th>
                <th class="qsl-num">{{ __('Yığılıb') }}</th><th>{{ __('Reyslər üzrə bölgü') }}</th><th class="qsl-noprint"></th></tr></thead>
            <tbody>
            @forelse ($groups as $g)
                <tr wire:key="w-{{ $g['key'] }}">
                    <td>@if ($g['location'])<b style="white-space:nowrap">{{ $g['location']->code }}</b>@else<span style="color:#dc2626">{{ __('stok yoxdur') }}</span>@endif</td>
                    <td>{{ $g['item']->name }}<br><span class="qsl-sub">{{ $g['item']->sku }}</span></td>
                    <td>{{ $g['lot']?->lot_no ?? '—' }}@if ($g['lot']?->expiry_date)<br><span class="qsl-sub">{{ $g['lot']->expiry_date->format('d.m.Y') }}</span>@endif</td>
                    <td class="qsl-num"><b>{{ $num($g['qty']) }}</b> {{ $g['item']->unit }}</td>
                    <td class="qsl-num">{{ $num($g['done']) }}</td>
                    <td><div class="qsl-split">@foreach ($g['split'] as $s)<span class="qsl-part">{{ $s['trip'] }}{{ $s['plate'] ? ' · '.$s['plate'] : '' }} · <b>{{ $num($s['qty']) }}</b></span>@endforeach</div></td>
                    <td class="qsl-noprint">@if ($g['open'] && $g['location']){{ ($this->pickGroupAction)(['key' => $g['key']]) }}@endif</td>
                </tr>
            @empty
                <tr><td colspan="7" class="qsl-sub">{{ __('Tapşırıq yoxdur.') }}</td></tr>
            @endforelse
            </tbody>
        </table>
        </div>
    </x-filament::section>
</x-filament-panels::page>
