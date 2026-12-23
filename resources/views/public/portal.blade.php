@extends('public.portal-layout', ['title' => __('Sifarişlərim')])
@section('body')
    @php
        $num = fn ($v) => rtrim(rtrim(number_format((float) $v, 3, '.', ''), '0'), '.');
        $open = $orders->filter(fn ($o) => ! $o->status->isFinal());
        $done = $orders->filter(fn ($o) => $o->status->isFinal());
    @endphp
    <header>
        <div><h1>{{ $customer->name }}</h1><div class="muted">{{ $company }}@if ($phone) · <a class="link" href="tel:{{ $phone }}">{{ $phone }}</a>@endif</div></div>
        @if ($canOrder)<a class="btn" href="{{ route('portal.order', $token) }}">{{ __('Yeni sifariş') }}</a>@endif
    </header>
    @if (session('placed'))<div class="note ok" role="status">{{ __('Sifarişiniz qəbul olundu: :n', ['n' => session('placed')]) }}</div>@endif

    @foreach ([[__('Aktiv sifarişlər'), $open, __('Aktiv sifariş yoxdur.')], [__('Son 90 gün'), $done, __('Tamamlanmış sifariş yoxdur.')]] as [$heading, $group, $empty])
        <h2>{{ $heading }}</h2>
        @forelse ($group as $order)
            @php
                $stop = $order->tripStop;
                $live = $stop && $order->trip && in_array($order->trip->status, [\App\Enums\TripStatus::Ready, \App\Enums\TripStatus::InProgress], true);
            @endphp
            <article class="card">
                <div class="row">
                    <strong>{{ $order->number }}</strong>
                    <span class="chip chip-{{ $order->status->getColor() }}">{{ $order->status->getLabel() }}</span>
                </div>
                <div class="muted">
                    @if ($order->delivered_at){{ __('Çatdırılıb') }}: {{ $order->delivered_at->copy()->timezone($timezone)->format('d.m.Y H:i') }}
                    @elseif ($order->delivery_date){{ __('Çatdırılma') }}: {{ $order->delivery_date->format('d.m.Y') }}@endif
                    @if ($showPrices) · {{ number_format((float) $order->total_amount, 2, '.', ' ') }} {{ $order->currency }}@endif
                </div>
                @if ($live)<a class="link" href="{{ route('track', $stop->tracking_token) }}">{{ __('Xəritədə izlə') }}</a>@endif
                <details><summary>{{ __('Məhsullar (:n)', ['n' => $order->lines->count()]) }}</summary>
                    <ul>
                        @foreach ($order->lines as $line)
                            <li>{{ $line->name }} — {{ $num($line->quantity) }} {{ $line->unit }}@if ($line->delivered_qty !== null && abs($line->delivered_qty - $line->quantity) > 0.0001) <span class="muted">({{ __('çatdırılıb: :q', ['q' => $num($line->delivered_qty)]) }})</span>@endif</li>
                        @endforeach
                    </ul>
                </details>
            </article>
        @empty
            <p class="muted">{{ $empty }}</p>
        @endforelse
    @endforeach
@endsection
