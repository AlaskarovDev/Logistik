<div x-data="{ full: false }" @keydown.escape.window="full = false"
     :style="full ? 'position:fixed;inset:0;z-index:50;padding:16px;background:rgba(9,9,11,.7)' : ''">
    <div style="position:relative;height:100%">
        <button type="button" @click="full = !full; $nextTick(() => window.dispatchEvent(new Event('resize')))"
                style="position:absolute;top:10px;right:10px;z-index:1;background:#fff;color:#0f172a;border-radius:8px;padding:5px 10px;font-size:12px;font-weight:600;box-shadow:0 1px 4px rgba(0,0,0,.3)"
                x-text="full ? '{{ __('Bağla') }}' : '{{ __('Tam görünüş') }}'"></button>
        <div wire:ignore x-data="qslTripMap(@js($getState()))" :style="full ? 'height:calc(100vh - 32px)' : 'height:520px'" style="border-radius:12px;overflow:hidden">
            <div x-ref="map" style="height:100%;width:100%"></div>
        </div>
    </div>
</div>
