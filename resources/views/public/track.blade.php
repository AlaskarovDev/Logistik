<!doctype html>
<html lang="az">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex, nofollow">
    <meta name="referrer" content="no-referrer">
    @if (! $expired && ($trip_status ?? null) === \App\Enums\TripStatus::InProgress)
        <meta http-equiv="refresh" content="30">
    @endif
    <title>{{ __('Çatdırılma izləmə') }} — {{ $company }}</title>
    <style>
        :root { --bg:#f8fafc; --card:#fff; --text:#0f172a; --muted:#64748b; --line:#e2e8f0; --brand:#0284c7; }
        @media (prefers-color-scheme: dark) { :root { --bg:#0b1220; --card:#111827; --text:#e5e7eb; --muted:#94a3b8; --line:#1f2937; } }
        * { box-sizing:border-box; }
        body { margin:0; background:var(--bg); color:var(--text); font:15px/1.5 system-ui,-apple-system,"Segoe UI",Roboto,sans-serif; }
        main { max-width:520px; margin:0 auto; padding:16px; }
        .card { background:var(--card); border:1px solid var(--line); border-radius:14px; padding:16px; margin-bottom:12px; }
        .muted { color:var(--muted); font-size:13px; }
        .status { display:inline-block; padding:4px 10px; border-radius:999px; font-weight:600; font-size:13px; }
        h1 { font-size:18px; margin:0 0 4px; }
        .big { font-size:26px; font-weight:700; margin:6px 0; }
        #map { height:320px; border-radius:12px; overflow:hidden; margin-top:10px; }
        .legend { display:flex; gap:14px; margin-top:8px; font-size:13px; color:var(--muted); }
        .legend i { display:inline-block; width:10px; height:10px; border-radius:999px; margin-right:5px; vertical-align:middle; }
    </style>
    @if (! $expired && ($live || $destination))
        <link rel="stylesheet" href="{{ asset('vendor/leaflet/leaflet.css') }}">
        <script src="{{ asset('vendor/leaflet/leaflet.js') }}"></script>
    @endif
</head>
<body>
<main>
    <div class="muted">{{ $company }}</div>
    @if ($expired)
        <div class="card"><h1>{{ __('Link müddəti bitib') }}</h1><p class="muted">{{ __('Bu izləmə linki artıq aktiv deyil.') }}</p></div>
    @else
        @php
            [$label, $color] = match (true) {
                $stop_status === \App\Enums\StopStatus::Completed => [__('Çatdırılıb'), '#16a34a'],
                $stop_status === \App\Enums\StopStatus::Partial => [__('Qismən çatdırılıb'), '#d97706'],
                $stop_status === \App\Enums\StopStatus::Failed => [__('Çatdırılmayıb'), '#dc2626'],
                $stop_status === \App\Enums\StopStatus::Arrived => [__('Kuryer ünvandadır'), '#0284c7'],
                $trip_status === \App\Enums\TripStatus::InProgress => [__('Yoldadır'), '#0284c7'],
                default => [__('Hazırlanır'), '#64748b'],
            };
        @endphp
        <div class="card">
            <h1>{{ $customer }}</h1>
            <div class="muted">{{ __('Sifariş') }}: {{ implode(', ', $orders) }} · {{ $date }}</div>
            <p><span class="status" style="background:{{ $color }}1a;color:{{ $color }}">{{ $label }}</span></p>

            @if ($stop_status->isDone())
                <div class="muted">{{ $completed_at }}</div>
            @elseif ($eta_from)
                <div class="muted">{{ __('Təxmini çatma vaxtı') }}</div>
                <div class="big">{{ $eta_from }} – {{ $eta_to }}</div>
                @if ($pending_before !== null)
                    <div class="muted">{{ $pending_before === 0 ? __('Növbəti dayanacaq sizsiniz') : __(':n dayanacaq qalıb', ['n' => $pending_before]) }}</div>
                @endif
            @endif
        </div>

        @if ($driver)
            <div class="card">
                <div class="muted">{{ __('Kuryer') }}</div>
                <div><b>{{ $driver }}</b> @if ($plate) · {{ $plate }} @endif</div>
                @if ($live || $destination)
                    <div id="map"></div>
                    <div class="legend">
                        <span><i style="background:#0284c7"></i>{{ __('Sizin ünvan') }}</span>
                        @if ($live)
                            <span><i style="background:#16a34a"></i>{{ __('Kuryer') }} · {{ $live['age_min'] < 2 ? __('indi') : __(':n dəq əvvəl', ['n' => $live['age_min']]) }}</span>
                        @else
                            <span>{{ __('Kuryerin mövqeyi hələ məlum deyil') }}</span>
                        @endif
                    </div>
                @endif
            </div>
        @endif
    @endif
</main>
@if (! $expired && $driver && ($live || $destination))
    <script>
        (function () {
            const map = L.map('map', { zoomControl: true, attributionControl: true });
            L.tileLayer('https://{s}.tile.openstreetmap.org/{z}/{x}/{y}.png', { maxZoom: 18, attribution: '&copy; OpenStreetMap' }).addTo(map);
            const points = [];
            @if ($live)
                points.push(L.circleMarker([{{ $live['lat'] }}, {{ $live['lng'] }}], { radius: 9, color: '#fff', weight: 3, fillColor: '#16a34a', fillOpacity: 1 }).addTo(map));
            @endif
            @if ($destination)
                points.push(L.circleMarker([{{ $destination['lat'] }}, {{ $destination['lng'] }}], { radius: 8, color: '#fff', weight: 3, fillColor: '#0284c7', fillOpacity: 1 }).addTo(map));
            @endif
            if (points.length > 1) {
                map.fitBounds(L.featureGroup(points).getBounds().pad(0.3));
            } else {
                map.setView(points[0].getLatLng(), 15);
            }
        })();
    </script>
@endif
</body>
</html>
