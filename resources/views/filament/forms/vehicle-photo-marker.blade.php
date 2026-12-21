<x-dynamic-component :component="$getFieldWrapperView()" :field="$field">
    {{-- Marks the cargo space (drag a rectangle) and the axles (click on each wheel centre) on the model photo.
         State: {box: {x, y, w, h}, axles: [x, ...], ratio} — all in % of the image. --}}
    <div
        wire:ignore
        x-data="{
            state: $wire.$entangle(@js($getStatePath())),
            mode: 'box',
            drag: null,
            readonly: @js($isDisabled()),
            init() {
                if (! this.state || typeof this.state !== 'object') this.state = { box: null, axles: [], ratio: null };
                this.mode = this.state.box ? 'axle' : 'box';
            },
            pct(e) {
                const r = this.$refs.img.getBoundingClientRect();
                const c = (v) => Math.round(Math.min(100, Math.max(0, v)) * 100) / 100;
                return { x: c((e.clientX - r.left) / r.width * 100), y: c((e.clientY - r.top) / r.height * 100) };
            },
            loaded() {
                const i = this.$refs.img;
                if (i.naturalHeight) this.state = { ...(this.state || {}), ratio: Math.round(i.naturalWidth / i.naturalHeight * 1000) / 1000 };
            },
            down(e) {
                if (this.readonly) return;
                const p = this.pct(e);
                if (this.mode === 'axle') {
                    const axles = [...(this.state.axles || [])];
                    const near = axles.findIndex((x) => Math.abs(x - p.x) < 1.5);
                    if (near >= 0) axles.splice(near, 1); else if (axles.length < 6) axles.push(p.x);
                    this.state = { ...this.state, axles: axles.sort((a, b) => a - b) };
                    return;
                }
                this.drag = { x0: p.x, y0: p.y, x: p.x, y: p.y };
                e.target.setPointerCapture?.(e.pointerId);
            },
            move(e) { if (this.drag) { const p = this.pct(e); this.drag.x = p.x; this.drag.y = p.y; } },
            up() {
                if (! this.drag) return;
                const d = this.drag; this.drag = null;
                const box = { x: Math.min(d.x0, d.x), y: Math.min(d.y0, d.y), w: Math.abs(d.x - d.x0), h: Math.abs(d.y - d.y0) };
                if (box.w > 2 && box.h > 2) {
                    for (const k in box) box[k] = Math.round(box[k] * 100) / 100;
                    this.state = { ...this.state, box };
                    this.mode = 'axle';
                }
            },
            get rect() {
                if (this.drag) { const d = this.drag; return { x: Math.min(d.x0, d.x), y: Math.min(d.y0, d.y), w: Math.abs(d.x - d.x0), h: Math.abs(d.y - d.y0) }; }
                return this.state?.box;
            },
            reset() { this.state = { box: null, axles: [], ratio: this.state?.ratio ?? null }; this.mode = 'box'; },
        }"
        class="qsl-marker"
    >
        @if ($photo)
            <div class="qsl-marker-bar">
                <button type="button" class="qsl-btn" :class="mode === 'box' && 'is-on'" @click="mode = 'box'" :disabled="readonly">{{ __('1. Kuzovu çək') }}</button>
                <button type="button" class="qsl-btn" :class="mode === 'axle' && 'is-on'" @click="mode = 'axle'" :disabled="readonly">{{ __('2. Oxları qeyd et') }}</button>
                <button type="button" class="qsl-btn" @click="reset()" :disabled="readonly">{{ __('Sıfırla') }}</button>
                <span class="qsl-muted" x-text="mode === 'box'
                    ? @js(__('Siçanı basıb kuzovun yük yerini (içini) çəkin.'))
                    : @js(__('Hər təkərin mərkəzinə klikləyin (öndən arxaya). Yenidən klik silir.'))"></span>
            </div>
            <div class="qsl-marker-stage" :class="mode === 'box' ? 'is-box' : 'is-axle'"
                 @pointerdown.prevent="down($event)" @pointermove="move($event)" @pointerup="up()" @pointerleave="up()">
                <img x-ref="img" src="{{ $photo }}" alt="{{ __('Maşın modelinin fotosu') }}" draggable="false" @load="loaded()" x-init="$el.complete && loaded()">
                <template x-if="rect">
                    <div class="qsl-marker-box" :style="`left:${rect.x}%;top:${rect.y}%;width:${rect.w}%;height:${rect.h}%`">
                        <span>{{ __('Yük yeri') }}</span>
                    </div>
                </template>
                <template x-for="(x, i) in (state?.axles || [])" :key="i + '-' + x">
                    <div class="qsl-marker-axle" :style="`left:${x}%`"><b x-text="i + 1"></b></div>
                </template>
            </div>
            <div class="qsl-muted" style="font-size:12px;margin-top:6px">
                <span x-show="state?.box">{{ __('Kuzov işarələnib.') }}</span>
                <span x-text="`{{ __('Oxlar') }}: ${(state?.axles || []).length}`"></span>
                · {{ __('Dartqı + qoşquda: ön, aparıcı və qoşqu təkərlərinin hamısını qeyd edin.') }}
                · {{ __('Dəyişiklikdən sonra «Yadda saxla» basın.') }}
            </div>
        @endif
    </div>
</x-dynamic-component>
