<!doctype html>
<html lang="az">
<head>
    <meta charset="utf-8">
    <title>{{ __('Etiketlər') }} ({{ $packages->count() }})</title>
    <style>
        @page { size: 100mm 150mm; margin: 0; }
        * { box-sizing: border-box; }
        body { margin: 0; font: 11pt/1.3 system-ui, -apple-system, "Segoe UI", Roboto, sans-serif; color: #000; }
        .label { width: 100mm; height: 150mm; padding: 5mm; display: flex; flex-direction: column; page-break-after: always; break-after: page; overflow: hidden; }
        .label:last-child { page-break-after: auto; break-after: auto; }
        .top { display: flex; justify-content: space-between; border-bottom: .5mm solid #000; padding-bottom: 2mm; font-size: 10pt; }
        .stop { font-size: 34pt; font-weight: 800; line-height: 1; }
        .cust { font-size: 15pt; font-weight: 700; margin-top: 2.5mm; max-height: 14mm; overflow: hidden; }
        .addr { max-height: 15mm; overflow: hidden; }
        .grid { display: grid; grid-template-columns: 1fr 1fr; gap: 1.5mm 4mm; margin-top: 3mm; }
        .grid span { display: block; font-size: 8pt; }
        .list { font-size: 8.5pt; margin-top: 2mm; flex: 1; min-height: 0; overflow: hidden; }
        .bar { text-align: center; font: 10pt ui-monospace, Menlo, Consolas, monospace; }
        .bar svg { width: 80mm; height: 26mm; display: block; margin: 0 auto 1mm; }
        .toolbar { padding: 12px; }
        @media screen { .label { border: 1px dashed #999; margin: 0 0 12px 12px; } }
        @media print { .toolbar { display: none; } }
    </style>
</head>
<body>
<div class="toolbar"><button onclick="window.print()">{{ __('Çap et') }}</button> {{ __(':n etiket, 100 × 150 mm', ['n' => $packages->count()]) }}</div>
@foreach ($packages as $p)
    @php $o = $p->order; @endphp
    <section class="label">
        <div class="top">
            <div>{{ app(\App\Support\Tenancy\CurrentTenant::class)->getOrFail()->name }}<br><b>{{ $o->trip?->number ?? '—' }}</b> · {{ $o->trip?->vehicle?->plate ?? '—' }}<br>{{ ($o->trip?->planned_date ?? $o->delivery_date)?->format('d.m.Y') }}</div>
            <div style="text-align:right"><span style="font-size:8pt">{{ __('Dayanacaq') }}</span><div class="stop">{{ $o->tripStop?->sequence ?? '—' }}</div></div>
        </div>
        <div class="cust">{{ $o->ship_to_name ?: $o->customer?->name }}</div>
        <div class="addr">{{ $o->ship_to_address ?: trim(($o->customer?->city ?? '').' '.($o->customer?->address ?? '')) }}</div>
        <div class="grid">
            <div><span>{{ __('Sifariş') }}</span><b>{{ $o->number }}</b></div>
            <div><span>{{ __(\App\Models\Wms\Package::TYPES[$p->type] ?? $p->type) }}</span><b style="font-size:15pt">{{ $p->no }} / {{ $totals[$p->order_id] ?? 1 }}</b></div>
            @if ($p->weight_kg)<div><span>{{ __('Çəki') }}</span><b>{{ $p->weight_kg }} kq</b></div>@endif
            @if ($o->requires_cold)<div><span>{{ __('Saxlanma') }}</span><b>❄ {{ __('SOYUQ') }}</b></div>@endif
        </div>
        <div class="list">@foreach ($p->contents ?? [] as $c)<div>{{ $c['qty'] }} {{ $c['unit'] ?? '' }} · {{ $c['name'] }}</div>@endforeach</div>
        <div class="bar">{!! \App\Support\Barcode\Code128::sscc($p->sscc) !!}(00) {{ $p->sscc }}</div>
    </section>
@endforeach
</body>
</html>
