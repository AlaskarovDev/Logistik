<div x-data="{ full: false }" @keydown.escape.window="full && (full = false, $nextTick(() => window.dispatchEvent(new Event('resize'))))"
     :style="full ? { position: 'fixed', inset: '0', zIndex: 50, padding: '16px', background: 'rgba(9,9,11,.7)' } : { position: 'static', padding: '0', background: 'transparent' }">
    <div style="position:relative">
        <button type="button" @click="full = !full; $nextTick(() => window.dispatchEvent(new Event('resize')))"
                style="position:absolute;top:10px;right:10px;z-index:1;background:#fff;color:#0f172a;border-radius:8px;padding:5px 10px;font-size:12px;font-weight:600;box-shadow:0 1px 4px rgba(0,0,0,.3)"
                x-text="full ? '{{ __('Bağla') }}' : '{{ __('Tam görünüş') }}'"></button>
        <div wire:ignore x-data="qslTripMap(@js($getState()))" style="height:520px;border-radius:12px;overflow:hidden"
             :style="{ height: full ? 'calc(100vh - 32px)' : '520px' }">
            <div x-ref="map" style="height:100%;width:100%"></div>
        </div>
    </div>
</div>
