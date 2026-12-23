<x-filament-panels::page>
    @php
        $list = $this->record;
        $groups = $this->groups();
        $orders = $this->orders();
        $statusLabels = \App\Filament\App\Resources\Wms\PickLists\PickListResource::statusOptions();
    @endphp

    <style>
        .qsl-tbl { width: 100%; border-collapse: collapse; font-size: 13px; }
        .qsl-tbl th, .qsl-tbl td { padding: 6px 8px; border-bottom: 1px solid rgba(127,127,127,.18); text-align: left; vertical-align: top; }
        .qsl-tbl th { font-size: 12px; opacity: .7; font-weight: 600; }
        .qsl-num { text-align: right !important; white-space: nowrap; }
        .qsl-muted { opacity: .65; font-size: 12px; }
        .qsl-split { display: flex; flex-wrap: wrap; gap: 4px; }
        .qsl-chip { border: 1px solid rgba(127,127,127,.3); border-radius: 6px; padding: 1px 6px; font-size: 12px; }
        @media print { .fi-header-actions, .qsl-noprint, .fi-sidebar, .fi-topbar { display: none !important; } }
    </style>

    <x-filament::section>
        <div style="display:flex;flex-wrap:wrap;gap:24px;font-size:13px">
            <div><span class="qsl-muted">{{ __('Status') }}</span><br>
                <x-filament::badge :color="\App\Filament\App\Resources\Wms\PickLists\PickListResource::statusColor($list->status)">{{ $statusLabels[$list->status] ?? $list->status }}</x-filament::badge>
            </div>
            <div><span class="qsl-muted">{{ __('Reys') }}</span><br><b>{{ $list->trip?->number ?? '—' }}</b> · {{ $list->trip?->planned_date?->format('d.m.Y') }}</div>
            <div><span class="qsl-muted">{{ __('Sürücü / maşın') }}</span><br>{{ $list->trip?->driver?->name ?? '—' }} · {{ $list->trip?->vehicle?->plate ?? '—' }}</div>
            <div><span class="qsl-muted">{{ __('Hazırlıq zonası') }}</span><br>{{ $list->staging?->code ?? '—' }}</div>
            <div><span class="qsl-muted">{{ __('İcra') }}</span><br>{{ $groups->sum('done') }} / {{ $groups->sum('qty') }}</div>
        </div>
    </x-filament::section>

    <x-filament::section>
        <x-slot name="heading">{{ __('Yığım (yol ardıcıllığı ilə)') }}</x-slot>
        <table class="qsl-tbl">
            <thead>
            <tr>
                <th>{{ __('Yer') }}</th><th>{{ __('Məhsul') }}</th><th>{{ __('Partiya') }}</th>
                <th class="qsl-num">{{ __('Yığılacaq') }}</th><th class="qsl-num">{{ __('Yığılıb') }}</th>
                <th>{{ __('Dayanacaqlar üzrə bölgü') }}</th><th class="qsl-noprint"></th>
            </tr>
            </thead>
            <tbody>
            @forelse ($groups as $group)
                @php $open = $group['tasks']->contains(fn ($t) => $t->isOpen()); @endphp
                <tr wire:key="g-{{ $group['key'] }}">
                    <td>
                        @if ($group['location'])
                            <b style="white-space:nowrap">{{ $group['location']->code }}</b>
                        @else
                            <span style="color:#dc2626">{{ __('stok yoxdur') }}</span>
                        @endif
                    </td>
                    <td>{{ $group['item']->name }}<br><span class="qsl-muted">{{ $group['item']->sku }}</span></td>
                    <td>
                        {{ $group['lot']?->lot_no ?? '—' }}
                        @if ($group['lot']?->expiry_date)<br><span class="qsl-muted">{{ $group['lot']->expiry_date->format('d.m.Y') }}</span>@endif
                    </td>
                    <td class="qsl-num"><b>{{ rtrim(rtrim(number_format($group['qty'], 3, '.', ''), '0'), '.') }}</b> {{ $group['item']->unit }}</td>
                    <td class="qsl-num" style="color:{{ $group['done'] + 0.0005 >= $group['qty'] ? '#16a34a' : 'inherit' }}">
                        {{ rtrim(rtrim(number_format($group['done'], 3, '.', ''), '0'), '.') }}
                    </td>
                    <td>
                        <div class="qsl-split">
                            @foreach ($group['tasks'] as $task)
                                @php $order = $task->orderLine?->order; @endphp
                                <span class="qsl-chip" style="{{ $task->status === 'short' ? 'border-color:#dc2626' : '' }}">
                                    #{{ $order?->tripStop?->sequence ?? '?' }} · {{ $order?->number }} ·
                                    {{ rtrim(rtrim(number_format($task->quantity, 3, '.', ''), '0'), '.') }}
                                    @if ($task->status === 'short') <span style="color:#dc2626">({{ __('çatışmır') }})</span> @endif
                                </span>
                            @endforeach
                        </div>
                    </td>
                    <td class="qsl-noprint">
                        @if ($open && $group['location'])
                            {{ ($this->pickGroupAction)(['key' => $group['key']]) }}
                        @endif
                    </td>
                </tr>
            @empty
                <tr><td colspan="7" class="qsl-muted">{{ __('Tapşırıq yoxdur.') }}</td></tr>
            @endforelse
            </tbody>
        </table>
    </x-filament::section>

    <x-filament::section>
        <x-slot name="heading">{{ __('Yükləmə (sifarişlər üzrə)') }}</x-slot>
        <table class="qsl-tbl">
            <thead><tr><th>#</th><th>{{ __('Sifariş') }}</th><th>{{ __('Müştəri') }}</th><th>{{ __('Status') }}</th><th>{{ __('Qablaşma') }}</th><th class="qsl-noprint"></th></tr></thead>
            <tbody>
            @foreach ($orders as $order)
                <tr wire:key="o-{{ $order->id }}">
                    <td>{{ $order->tripStop?->sequence }}</td>
                    <td>{{ $order->number }}</td>
                    <td>{{ $order->customer?->name }}</td>
                    <td><x-filament::badge :color="$order->status->getColor()">{{ $order->status->getLabel() }}</x-filament::badge></td>
                    <td>
                        @if ($order->packages->isNotEmpty())
                            {{ __(':n yer', ['n' => $order->packages->count()]) }}
                            @if ($n = $order->packages->whereNotNull('loaded_at')->count())<span class="qsl-muted">({{ __(':n yüklənib', ['n' => $n]) }})</span>@endif
                        @else — @endif
                    </td>
                    <td class="qsl-noprint">
                        <div style="display:flex;flex-wrap:wrap;gap:6px;justify-content:flex-end;align-items:center">
                        @if (in_array($order->status->value, ['planned', 'picking', 'picked'], true) && ! $order->type->isCollected())
                            {{ ($this->packOrderAction)(['order' => $order->id]) }}
                            @if ($order->packages->isNotEmpty() && $order->packages->whereNotNull('loaded_at')->isEmpty())
                                {{ ($this->clearPackagesAction)(['order' => $order->id]) }}
                            @endif
                        @endif
                        @if ($order->packages->isNotEmpty())
                            <x-filament::button tag="a" size="sm" color="gray" icon="heroicon-o-tag" target="_blank" :href="route('packages.labels', ['order' => $order->id])">{{ __('Etiket') }}</x-filament::button>
                        @endif
                        @if ($this->orderLoadable($order))
                            {{ ($this->loadOrderAction)(['order' => $order->id]) }}
                        @endif
                        </div>
                    </td>
                </tr>
            @endforeach
            </tbody>
        </table>
    </x-filament::section>

</x-filament-panels::page>
