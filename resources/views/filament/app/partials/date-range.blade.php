{{-- Date range picker: one field + presets + two months. JS: public/js/qsl-daterange.js.
     $from / $to: Alpine expressions of the bound YYYY-MM-DD values; $set: an Alpine (a, b) => {...} callback. --}}
<div class="qsl-dr" x-data="qslDateRange({ from: () => {{ $from }}, to: () => {{ $to }}, set: {{ $set }} })"
     @keydown.escape.window="close()" @click.outside="close()">
    <button type="button" class="qsl-dr-trigger" :class="{ 'is-open': open, 'is-set': text }" @click="toggle()"
            :aria-expanded="open ? 'true' : 'false'" aria-haspopup="dialog">
        <x-filament::icon icon="heroicon-o-calendar-days" class="qsl-dr-ico" />
        <span class="qsl-dr-text" x-text="text || '{{ __('Bütün tarixlər') }}'"></span>
        <span class="qsl-dr-x" x-show="text" role="button" tabindex="0" aria-label="{{ __('Tarixi təmizlə') }}"
              @click.stop="clear()" @keydown.enter.stop.prevent="clear()">
            <x-filament::icon icon="heroicon-m-x-mark" style="width:14px;height:14px" />
        </span>
        <x-filament::icon icon="heroicon-m-chevron-down" class="qsl-dr-chev" x-show="!text" />
    </button>

    <div class="qsl-dr-pop" x-show="open" x-cloak x-transition.opacity.duration.120ms role="dialog" aria-label="{{ __('Tarix aralığı') }}">
        <div class="qsl-dr-presets">
            <template x-for="p in presets" :key="p.key">
                <button type="button" class="qsl-dr-preset" :class="{ 'is-on': activePreset === p.key }" @click="usePreset(p)" x-text="p.label"></button>
            </template>
        </div>
        <div class="qsl-dr-main">
            <div class="qsl-dr-months">
                <template x-for="(m, mi) in months()" :key="m.key">
                    <div class="qsl-dr-month">
                        <div class="qsl-dr-mhead">
                            <button type="button" class="qsl-dr-nav" x-show="mi === 0" @click="shift(-1)" aria-label="{{ __('Əvvəlki ay') }}">
                                <x-filament::icon icon="heroicon-m-chevron-left" style="width:16px;height:16px" />
                            </button>
                            <span class="qsl-dr-mtitle" x-text="m.title"></span>
                            <button type="button" class="qsl-dr-nav" x-show="mi === 1" @click="shift(1)" aria-label="{{ __('Növbəti ay') }}">
                                <x-filament::icon icon="heroicon-m-chevron-right" style="width:16px;height:16px" />
                            </button>
                        </div>
                        <div class="qsl-dr-grid">
                            <template x-for="w in weekdays" :key="w"><span class="qsl-dr-wd" x-text="w"></span></template>
                            <template x-for="(d, di) in m.cells" :key="m.key + '-' + di">
                                <span class="qsl-dr-cell" :class="d ? cls(d) : 'is-blank'">
                                    <button type="button" class="qsl-dr-day" x-show="d" x-text="d ? dayNum(d) : ''"
                                            @click="pick(d)" @mouseenter="hover = d" @focus="hover = d"></button>
                                </span>
                            </template>
                        </div>
                    </div>
                </template>
            </div>
            <div class="qsl-dr-foot">
                <span class="qsl-dr-draft" :class="{ 'is-hint': pickingEnd }"
                      x-text="pickingEnd ? '{{ __('Son tarixi seçin') }} · ' + draftText : draftText"></span>
                <span style="display:flex;gap:8px">
                    <button type="button" class="qsl-dr-btn" @click="clear()">{{ __('Təmizlə') }}</button>
                    <button type="button" class="qsl-dr-btn is-primary" @click="apply()" :disabled="!from">{{ __('Tətbiq et') }}</button>
                </span>
            </div>
        </div>
    </div>
</div>
