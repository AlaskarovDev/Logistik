{{--
    Load plan: the tractor cab seen from above (top-view floor map). The side views are images
    (public/images/vehicles or the company's own model photo).
    $p: unique id prefix for the gradients.
--}}
@php $p ??= 'lp'; @endphp
<svg viewBox="0 0 160 130" preserveAspectRatio="xMaxYMid meet" aria-hidden="true">
    <defs>
        <linearGradient id="{{ $p }}-roof" x1="0" y1="0" x2="0" y2="1"><stop offset="0" stop-color="#ffffff"/><stop offset=".5" stop-color="#f3f4f6"/><stop offset="1" stop-color="#dfe3e8"/></linearGradient>
        <linearGradient id="{{ $p }}-glass" x1="0" y1="0" x2="1" y2="0"><stop offset="0" stop-color="#1f2937"/><stop offset="1" stop-color="#4b5563"/></linearGradient>
    </defs>
    {{-- frame, fifth wheel and drive wheels behind the cab --}}
    <rect x="86" y="44" width="74" height="42" rx="3" fill="#4b5563"/>
    <rect x="100" y="16" width="34" height="14" rx="3" fill="#1f2937"/><rect x="100" y="100" width="34" height="14" rx="3" fill="#1f2937"/>
    <rect x="96" y="30" width="44" height="70" rx="6" fill="#6b7280"/>
    <circle cx="124" cy="65" r="20" fill="#9ca3af" stroke="#4b5563" stroke-width="2"/><path d="M124 65 L148 58 L148 72 Z" fill="#4b5563"/>
    <rect x="142" y="36" width="14" height="10" rx="3" fill="#d1d5db" stroke="#9ca3af"/>
    {{-- mirrors --}}
    <path d="M24 18 L14 6" stroke="#374151" stroke-width="3" stroke-linecap="round"/><rect x="6" y="1" width="16" height="7" rx="2" fill="#374151"/>
    <path d="M24 112 L14 124" stroke="#374151" stroke-width="3" stroke-linecap="round"/><rect x="6" y="122" width="16" height="7" rx="2" fill="#374151"/>
    {{-- cab --}}
    <rect x="12" y="14" width="84" height="102" rx="16" fill="url(#{{ $p }}-roof)" stroke="#9ca3af" stroke-width="2"/>
    <path d="M14 30 Q12 65 14 100 L24 104 Q21 65 24 26 Z" fill="url(#{{ $p }}-glass)"/>
    <rect x="34" y="24" width="52" height="82" rx="10" fill="none" stroke="#d1d5db" stroke-width="2"/>
    <rect x="48" y="46" width="24" height="38" rx="5" fill="#e5e7eb" stroke="#cbd5e1"/>
    <path d="M40 30 H80 M40 100 H80" stroke="#e5e7eb" stroke-width="2"/>
</svg>
