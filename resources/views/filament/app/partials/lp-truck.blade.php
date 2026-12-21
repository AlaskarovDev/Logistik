{{--
    Load plan truck illustration (SVG, no external images).
    $kind: 'semi' (tractor + curtainside trailer) | 'rigid' (box truck) | 'top' (tractor seen from above)
    $p: unique id prefix for gradients/symbols, so several drawings can share a page.
    Side views use viewBox 0 0 1000 300; the cargo space is where LoadPlan::art() says.
--}}
@php
    $kind ??= 'semi';
    $p ??= 'lp';
@endphp
@if ($kind === 'top')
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
@else
@php $semi = $kind === 'semi'; @endphp
<svg viewBox="0 0 1000 300" aria-hidden="true">
    <defs>
        <linearGradient id="{{ $p }}-cab" x1="0" y1="0" x2="0" y2="1"><stop offset="0" stop-color="#ffffff"/><stop offset=".55" stop-color="#f4f5f7"/><stop offset="1" stop-color="#d9dde3"/></linearGradient>
        <linearGradient id="{{ $p }}-glass" x1="0" y1="0" x2="1" y2="1"><stop offset="0" stop-color="#111827"/><stop offset=".6" stop-color="#374151"/><stop offset="1" stop-color="#6b7280"/></linearGradient>
        <linearGradient id="{{ $p }}-tank" x1="0" y1="0" x2="0" y2="1"><stop offset="0" stop-color="#f9fafb"/><stop offset=".45" stop-color="#d1d5db"/><stop offset="1" stop-color="#9ca3af"/></linearGradient>
        <linearGradient id="{{ $p }}-rim" x1="0" y1="0" x2="1" y2="1"><stop offset="0" stop-color="#f3f4f6"/><stop offset="1" stop-color="#9ca3af"/></linearGradient>
        <linearGradient id="{{ $p }}-box" x1="0" y1="0" x2="0" y2="1"><stop offset="0" stop-color="#fbfcfd"/><stop offset="1" stop-color="#eef1f4"/></linearGradient>
        <radialGradient id="{{ $p }}-shadow" cx=".5" cy=".5" r=".5"><stop offset="0" stop-color="#000" stop-opacity=".22"/><stop offset="1" stop-color="#000" stop-opacity="0"/></radialGradient>
        <symbol id="{{ $p }}-wheel" viewBox="-34 -34 68 68">
            <circle r="33" fill="#111827"/>
            <circle r="29" fill="none" stroke="#2b3240" stroke-width="3"/>
            <circle r="19" fill="url(#{{ $p }}-rim)" stroke="#6b7280" stroke-width="1.5"/>
            <circle r="12.5" fill="none" stroke="#9ca3af" stroke-width="1"/>
            <g fill="#6b7280"><circle cx="0" cy="-12" r="2"/><circle cx="10.4" cy="-6" r="2"/><circle cx="10.4" cy="6" r="2"/><circle cx="0" cy="12" r="2"/><circle cx="-10.4" cy="6" r="2"/><circle cx="-10.4" cy="-6" r="2"/></g>
            <circle r="6" fill="#4b5563"/><circle r="2.4" fill="#d1d5db"/>
        </symbol>
    </defs>

    <ellipse cx="500" cy="286" rx="500" ry="12" fill="url(#{{ $p }}-shadow)"/>

    @if ($semi)
        {{-- curtainside trailer --}}
        <rect x="240" y="10" width="752" height="200" rx="4" fill="url(#{{ $p }}-box)" stroke="#a3aab5" stroke-width="2.5"/>
        <rect x="240" y="10" width="752" height="13" rx="3" fill="#e5e7eb" stroke="#a3aab5" stroke-width="1.5"/>
        <rect x="248" y="23" width="736" height="176" fill="#f8fafc" stroke="#d6dbe2" stroke-width="1"/>
        <rect x="240" y="198" width="752" height="12" fill="#d1d5db" stroke="#a3aab5" stroke-width="1.5"/>
        <rect x="984" y="10" width="8" height="200" fill="#9ca3af"/>
        {{-- chassis, landing gear, side guard --}}
        <rect x="300" y="210" width="680" height="9" fill="#374151"/>
        <rect x="404" y="219" width="7" height="40" fill="#6b7280"/><rect x="420" y="219" width="7" height="40" fill="#6b7280"/>
        <rect x="396" y="256" width="40" height="6" rx="2" fill="#4b5563"/><rect x="398" y="232" width="34" height="4" fill="#9ca3af"/>
        <g fill="#b8bec7" stroke="#8b939e" stroke-width="1"><rect x="470" y="226" width="250" height="5" rx="2"/><rect x="470" y="240" width="250" height="5" rx="2"/></g>
        <g fill="#6b7280"><rect x="480" y="219" width="4" height="26"/><rect x="600" y="219" width="4" height="26"/><rect x="706" y="219" width="4" height="26"/></g>
        {{-- trailer tandem --}}
        <path d="M728 222 Q730 214 740 214 H950 Q960 214 962 222 V230 H728 Z" fill="#1f2937"/>
        <use href="#{{ $p }}-wheel" x="736" y="216" width="68" height="68"/>
        <use href="#{{ $p }}-wheel" x="811" y="216" width="68" height="68"/>
        <use href="#{{ $p }}-wheel" x="886" y="216" width="68" height="68"/>
        <rect x="962" y="216" width="30" height="22" rx="3" fill="#374151"/><rect x="976" y="220" width="12" height="7" rx="1.5" fill="#ef4444"/>
        {{-- tractor frame and fifth wheel --}}
        <rect x="40" y="204" width="296" height="14" rx="3" fill="#374151"/>
        <rect x="236" y="196" width="88" height="10" rx="2" fill="#4b5563"/>
    @else
        {{-- rigid box body --}}
        <rect x="236" y="10" width="756" height="200" rx="4" fill="url(#{{ $p }}-box)" stroke="#a3aab5" stroke-width="2.5"/>
        <rect x="236" y="10" width="756" height="13" rx="3" fill="#e5e7eb" stroke="#a3aab5" stroke-width="1.5"/>
        <rect x="244" y="23" width="740" height="176" fill="#f8fafc" stroke="#d6dbe2" stroke-width="1"/>
        <rect x="236" y="198" width="756" height="12" fill="#d1d5db" stroke="#a3aab5" stroke-width="1.5"/>
        <rect x="984" y="10" width="8" height="200" fill="#9ca3af"/>
        <rect x="40" y="204" width="944" height="14" rx="3" fill="#374151"/>
        <g fill="#b8bec7" stroke="#8b939e" stroke-width="1"><rect x="420" y="226" width="290" height="5" rx="2"/><rect x="420" y="240" width="290" height="5" rx="2"/></g>
        <g fill="#6b7280"><rect x="430" y="218" width="4" height="27"/><rect x="560" y="218" width="4" height="27"/><rect x="696" y="218" width="4" height="27"/></g>
        <path d="M748 222 Q750 212 762 212 H860 Q872 212 874 222 V230 H748 Z" fill="#1f2937"/>
        <use href="#{{ $p }}-wheel" x="777" y="216" width="68" height="68"/>
        <rect x="962" y="216" width="30" height="22" rx="3" fill="#374151"/><rect x="976" y="220" width="12" height="7" rx="1.5" fill="#ef4444"/>
    @endif

    {{-- tractor / cab (same for both) --}}
    <path d="M56 214 Q58 168 100 166 Q142 168 146 214 Z" fill="#2b3240"/>
    @if ($semi)<path d="M224 224 Q228 206 262 205 Q296 206 300 224" fill="none" stroke="#2b3240" stroke-width="7" stroke-linecap="round"/>@endif
    <rect x="{{ $semi ? 156 : 262 }}" y="206" width="64" height="30" rx="13" fill="url(#{{ $p }}-tank)" stroke="#7b8490" stroke-width="1.5"/>
    <path d="M{{ $semi ? 172 : 278 }} 207 V235 M{{ $semi ? 204 : 310 }} 207 V235" stroke="#7b8490" stroke-width="2"/>
    {{-- roof deflector and sleeper --}}
    <path d="M64 66 Q74 26 128 20 L214 16 Q226 16 226 28 L226 66 Z" fill="url(#{{ $p }}-cab)" stroke="#a3aab5" stroke-width="1.8"/>
    {{-- cab body --}}
    <path d="M26 210 L22 126 Q21 100 30 88 L40 74 Q46 64 62 63 L218 60 Q226 60 226 70 L226 210 Z" fill="url(#{{ $p }}-cab)" stroke="#a3aab5" stroke-width="1.8"/>
    <path d="M30 88 L40 74 Q46 64 62 63 L70 63 L44 132 L25 134 Q24 104 30 88 Z" fill="url(#{{ $p }}-glass)" opacity=".9"/>
    {{-- door + window --}}
    <path d="M46 76 L132 73 L134 202 L44 202 Z" fill="none" stroke="#c7ccd4" stroke-width="1.5"/>
    <path d="M56 80 L126 78 L127 132 L48 134 Q48 104 56 80 Z" fill="url(#{{ $p }}-glass)"/>
    <path d="M62 84 L96 83 L70 130 L52 130 Z" fill="#ffffff" opacity=".12"/>
    <rect x="112" y="146" width="14" height="4" rx="2" fill="#6b7280"/>
    {{-- sleeper window and side panel --}}
    <rect x="148" y="84" width="58" height="32" rx="5" fill="url(#{{ $p }}-glass)"/>
    <path d="M140 150 H222 M140 170 H222" stroke="#e3e6ea" stroke-width="2"/>
    {{-- front: grille, headlight, bumper --}}
    <rect x="21" y="140" width="10" height="42" rx="2" fill="#9ca3af"/>
    <path d="M21 148 H31 M21 156 H31 M21 164 H31 M21 172 H31" stroke="#6b7280" stroke-width="1.5"/>
    <rect x="18" y="184" width="24" height="10" rx="3" fill="#fef3c7" stroke="#9ca3af"/>
    <rect x="14" y="196" width="66" height="18" rx="4" fill="#4b5563"/>
    {{-- mirror --}}
    <path d="M32 96 L18 92" stroke="#374151" stroke-width="3" stroke-linecap="round"/>
    <rect x="6" y="78" width="13" height="44" rx="4" fill="#374151"/>
    {{-- steps --}}
    <rect x="132" y="178" width="24" height="5" rx="1.5" fill="#6b7280"/><rect x="132" y="194" width="24" height="5" rx="1.5" fill="#6b7280"/>
    {{-- tractor wheels --}}
    <use href="#{{ $p }}-wheel" x="66" y="216" width="68" height="68"/>
    @if ($semi)<use href="#{{ $p }}-wheel" x="228" y="216" width="68" height="68"/>@endif
</svg>
@endif
