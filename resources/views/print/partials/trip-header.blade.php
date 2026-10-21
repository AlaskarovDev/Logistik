<div class="meta">
    <div><span>{{ __('Tarix') }}</span>{{ $trip->planned_date->format('d.m.Y') }}</div>
    <div><span>{{ __('Anbar') }}</span>{{ $trip->warehouse?->name }}</div>
    <div><span>{{ __('Sürücü') }}</span>{{ $trip->driver?->name ?? '—' }} {{ $trip->driver?->phone }}</div>
    <div><span>{{ __('Maşın') }}</span>{{ $trip->vehicle?->plate ?? '—' }}</div>
    <div><span>{{ __('Dayanacaq') }}</span>{{ $trip->stops_count }}</div>
    <div><span>{{ __('Məsafə') }}</span>{{ number_format($trip->planned_distance_m / 1000, 1) }} km</div>
    <div><span>{{ __('Başlanğıc / qayıdış') }}</span>{{ $trip->planned_start_at?->format('H:i') }} – {{ $trip->planned_end_at?->format('H:i') }}</div>
    <div><span>{{ __('Çap') }}</span>{{ now()->format('d.m.Y H:i') }}</div>
</div>
