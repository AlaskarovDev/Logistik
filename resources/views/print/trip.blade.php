<!doctype html>
<html lang="az">
<head>
    <meta charset="utf-8">
    <title>{{ $trip->number }}</title>
    <style>
        * { box-sizing: border-box; }
        body { font: 12px/1.4 system-ui, -apple-system, "Segoe UI", Roboto, sans-serif; color: #111; margin: 24px; }
        h1 { font-size: 18px; margin: 0 0 4px; }
        h2 { font-size: 14px; margin: 24px 0 8px; border-bottom: 2px solid #111; padding-bottom: 4px; }
        .meta { display: grid; grid-template-columns: repeat(4, 1fr); gap: 4px 16px; margin: 12px 0; }
        .meta div span { color: #555; display: block; font-size: 11px; }
        table { width: 100%; border-collapse: collapse; }
        th, td { border: 1px solid #999; padding: 4px 6px; text-align: left; vertical-align: top; }
        th { background: #f1f1f1; font-size: 11px; }
        td.num, th.num { text-align: right; white-space: nowrap; }
        .sign { height: 34px; }
        .page-break { page-break-before: always; }
        .toolbar { margin-bottom: 16px; }
        @media print { .toolbar { display: none; } body { margin: 10mm; } }
    </style>
</head>
<body>
<div class="toolbar"><button onclick="window.print()">🖨 {{ __('Çap et') }}</button></div>

@php
    $header = function () use ($trip) {
        return view()->make('print.partials.trip-header', ['trip' => $trip])->render();
    };
@endphp

<h1>{{ __('Marşrut vərəqi') }} — {{ $trip->number }}</h1>
{!! $header() !!}

<table>
    <thead>
    <tr>
        <th>#</th><th>{{ __('Müştəri / ünvan') }}</th><th>{{ __('Sifarişlər') }}</th><th class="num">{{ __('Plan') }}</th>
        <th class="num">{{ __('Kq') }}</th><th class="num">{{ __('Məbləğ') }}</th><th class="num">{{ __('Toplanacaq') }}</th><th style="width:120px">{{ __('Qəbul edən / imza') }}</th>
    </tr>
    </thead>
    <tbody>
    @foreach ($trip->stops as $stop)
        <tr>
            <td>{{ $stop->sequence }}</td>
            <td><b>{{ $stop->customer?->name }}</b><br>{{ $stop->customer?->address }} {{ $stop->customer?->phone }}</td>
            <td>{{ $stop->orders->pluck('number')->implode(', ') }}</td>
            <td class="num">{{ $stop->planned_arrival_at?->format('H:i') }}</td>
            <td class="num">{{ number_format($stop->orders->sum('total_weight_kg'), 1) }}</td>
            <td class="num">{{ number_format($stop->orders->sum(fn ($o) => (float) $o->total_amount), 2) }}</td>
            <td class="num">{{ number_format($stop->orders->sum(fn ($o) => (float) $o->cod_amount), 2) }}</td>
            <td class="sign"></td>
        </tr>
    @endforeach
    </tbody>
    <tfoot>
    <tr>
        <th colspan="4">{{ __('Cəmi') }}</th>
        <th class="num">{{ number_format($trip->total_weight_kg, 1) }}</th>
        <th class="num">{{ number_format((float) $trip->total_amount, 2) }}</th>
        <th class="num">{{ number_format((float) $trip->cod_amount, 2) }}</th>
        <th></th>
    </tr>
    </tfoot>
</table>

<div class="page-break"></div>
<h1>{{ __('Yükləmə vərəqi') }} — {{ $trip->number }}</h1>
{!! $header() !!}

<h2>{{ __('Məhsullar üzrə cəm') }}</h2>
<table>
    <thead><tr><th>{{ __('Kod') }}</th><th>{{ __('Məhsul') }}</th><th class="num">{{ __('Miqdar') }}</th><th>{{ __('Vahid') }}</th><th class="num">{{ __('Kq') }}</th><th style="width:60px">✓</th></tr></thead>
    <tbody>
    @foreach ($totals as $row)
        <tr><td>{{ $row['sku'] }}</td><td>{{ $row['name'] }}</td><td class="num">{{ rtrim(rtrim(number_format($row['qty'], 3, '.', ''), '0'), '.') }}</td><td>{{ $row['unit'] }}</td><td class="num">{{ number_format($row['kg'], 1) }}</td><td></td></tr>
    @endforeach
    </tbody>
</table>

<h2>{{ __('Yükləmə ardıcıllığı (son dayanacaq birinci)') }}</h2>
<table>
    <thead><tr><th>{{ __('Dayanacaq') }}</th><th>{{ __('Kod') }}</th><th>{{ __('Məhsul') }}</th><th class="num">{{ __('Miqdar') }}</th><th>{{ __('Vahid') }}</th></tr></thead>
    <tbody>
    @foreach ($loading as $row)
        <tr><td>#{{ $row['seq'] }}</td><td>{{ $row['sku'] }}</td><td>{{ $row['name'] }}</td><td class="num">{{ rtrim(rtrim(number_format($row['qty'], 3, '.', ''), '0'), '.') }}</td><td>{{ $row['unit'] }}</td></tr>
    @endforeach
    </tbody>
</table>

<p style="margin-top:32px;display:flex;gap:64px">
    <span>{{ __('Anbardar') }}: ____________________</span>
    <span>{{ __('Sürücü') }}: ____________________</span>
</p>
</body>
</html>
