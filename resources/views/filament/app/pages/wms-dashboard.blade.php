<x-filament-panels::page>
    @php
        $stats = $this->stats();
        $taskLabels = \App\Filament\App\Resources\Wms\Tasks\WarehouseTaskResource::typeOptions();
        $cards = [
            [__('Stokda olan SKU'), number_format($stats['skus'])],
            [__('Cəmi vahid'), rtrim(rtrim(number_format($stats['units'], 3, '.', ' '), '0'), '.')],
            [__('Bu gün gözlənilən qəbul'), $stats['receipts_today']],
            [__('Yığılan vərəqlər'), $stats['picking']],
            [__('30 gündə bitən partiyalar'), $stats['expiring']],
        ];
    @endphp

    <style>
        .qsl-cards { display: grid; grid-template-columns: repeat(auto-fill, minmax(180px, 1fr)); gap: 12px; }
        .qsl-card { border: 1px solid rgba(127,127,127,.22); border-radius: 12px; padding: 14px; }
        .qsl-card .v { font-size: 26px; font-weight: 700; line-height: 1.2; }
        .qsl-card .l { font-size: 12px; opacity: .7; }
        .qsl-tbl { width: 100%; border-collapse: collapse; font-size: 13px; }
        .qsl-tbl th, .qsl-tbl td { padding: 6px 8px; border-bottom: 1px solid rgba(127,127,127,.18); text-align: left; }
        .qsl-tbl th { font-size: 12px; opacity: .7; }
        .qsl-num { text-align: right !important; }
    </style>

    <div class="qsl-cards">
        @foreach ($cards as [$label, $value])
            <div class="qsl-card"><div class="v">{{ $value }}</div><div class="l">{{ $label }}</div></div>
        @endforeach
        <div class="qsl-card">
            <div class="v">{{ array_sum($stats['tasks']) }}</div>
            <div class="l">{{ __('Açıq tapşırıqlar') }}
                @foreach ($stats['tasks'] as $type => $n) · {{ $taskLabels[$type] ?? $type }}: {{ $n }} @endforeach
            </div>
        </div>
    </div>

    <x-filament::section>
        <x-slot name="heading">{{ __('Son istifadə tarixi yaxınlaşan partiyalar') }}</x-slot>
        <table class="qsl-tbl">
            <thead><tr><th>{{ __('Məhsul') }}</th><th>{{ __('Partiya') }}</th><th>{{ __('Son istifadə') }}</th><th>{{ __('Yer') }}</th><th class="qsl-num">{{ __('Miqdar') }}</th></tr></thead>
            <tbody>
            @forelse ($this->expiringLots() as $level)
                <tr>
                    <td>{{ $level->item?->name }} <span style="opacity:.6">{{ $level->item?->sku }}</span></td>
                    <td>{{ $level->lot?->lot_no }}</td>
                    <td style="color:{{ $level->lot?->expiry_date?->lt(today()) ? '#dc2626' : '#d97706' }}">{{ $level->lot?->expiry_date?->format('d.m.Y') }}</td>
                    <td>{{ $level->location?->code }}</td>
                    <td class="qsl-num">{{ rtrim(rtrim(number_format($level->quantity, 3, '.', ''), '0'), '.') }}</td>
                </tr>
            @empty
                <tr><td colspan="5" style="opacity:.6">{{ __('Yoxdur.') }}</td></tr>
            @endforelse
            </tbody>
        </table>
    </x-filament::section>

    <x-filament::section>
        <x-slot name="heading">{{ __('Minimumdan aşağı yığım rəfləri') }}</x-slot>
        <table class="qsl-tbl">
            <thead><tr><th>{{ __('Yer') }}</th><th>{{ __('Məhsul') }}</th><th class="qsl-num">{{ __('Mövcud') }}</th><th class="qsl-num">{{ __('Min') }}</th><th class="qsl-num">{{ __('Maks') }}</th></tr></thead>
            <tbody>
            @forelse ($this->lowPickFaces() as $row)
                <tr>
                    <td>{{ $row['face']->location?->code }}</td>
                    <td>{{ $row['face']->item?->name }}</td>
                    <td class="qsl-num" style="color:#dc2626">{{ $row['on_hand'] }}</td>
                    <td class="qsl-num">{{ $row['face']->min_qty }}</td>
                    <td class="qsl-num">{{ $row['face']->max_qty }}</td>
                </tr>
            @empty
                <tr><td colspan="5" style="opacity:.6">{{ __('Yoxdur.') }}</td></tr>
            @endforelse
            </tbody>
        </table>
    </x-filament::section>
</x-filament-panels::page>
