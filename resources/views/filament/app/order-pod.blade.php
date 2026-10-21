@php $proofs = $getState(); @endphp
<div style="display:flex;flex-direction:column;gap:16px">
    @foreach ($proofs as $pod)
        <div style="border:1px solid rgba(127,127,127,.25);border-radius:10px;padding:12px">
            <div style="display:flex;flex-wrap:wrap;gap:12px;align-items:center;font-size:13px">
                <x-filament::badge :color="match ($pod->outcome) { 'completed' => 'success', 'partial' => 'warning', default => 'danger' }">
                    {{ \App\Enums\StopStatus::tryFrom($pod->outcome)?->getLabel() ?? $pod->outcome }}
                </x-filament::badge>
                <span>{{ $pod->occurred_at->format('d.m.Y H:i') }}</span>
                <span>{{ __('Sürücü') }}: <b>{{ $pod->driver?->name ?? '—' }}</b></span>
                <span>{{ __('Reys') }}: {{ $pod->stop?->trip?->number ?? '—' }}</span>
                @if ($pod->recipient_name)<span>{{ __('Qəbul edən') }}: <b>{{ $pod->recipient_name }}</b></span>@endif
                @if ($pod->distance_m !== null)
                    <span style="color:{{ $pod->outside_geofence ? '#dc2626' : 'inherit' }}">
                        {{ __('Müştəriyə məsafə') }}: {{ $pod->distance_m }} m @if ($pod->outside_geofence) ({{ __('zonadan kənar') }}) @endif
                    </span>
                @endif
                @if ($pod->lat)
                    <a href="https://www.openstreetmap.org/?mlat={{ $pod->lat }}&mlon={{ $pod->lng }}#map=18/{{ $pod->lat }}/{{ $pod->lng }}" target="_blank" rel="noopener" style="text-decoration:underline">{{ __('Xəritədə') }}</a>
                @endif
            </div>
            @if ($pod->note)<p style="margin-top:6px;font-size:13px">{{ $pod->note }}</p>@endif
            <div style="display:flex;flex-wrap:wrap;gap:8px;margin-top:10px">
                @if ($pod->signature_path)
                    <a href="{{ route('pod.file', [$pod, 'signature']) }}" target="_blank">
                        <img src="{{ route('pod.file', [$pod, 'signature']) }}" alt="signature" style="height:90px;background:#fff;border:1px solid #ddd;border-radius:6px">
                    </a>
                @endif
                @foreach ($pod->photo_paths ?? [] as $i => $path)
                    <a href="{{ route('pod.file', [$pod, 'photo', $i]) }}" target="_blank">
                        <img src="{{ route('pod.file', [$pod, 'photo', $i]) }}" alt="photo" loading="lazy" style="height:90px;border-radius:6px;object-fit:cover">
                    </a>
                @endforeach
            </div>
        </div>
    @endforeach
</div>
