<x-filament-panels::page>
    <style>
        .qgb { --qgb-border: var(--gray-200); --qgb-muted: var(--gray-500); --qgb-soft: var(--gray-50); --qgb-card: #fff; }
        .dark .qgb { --qgb-border: rgba(255,255,255,.1); --qgb-muted: var(--gray-400); --qgb-soft: rgba(255,255,255,.04); --qgb-card: var(--gray-900); }
        .qgb { display:grid; grid-template-columns:minmax(0,1fr); gap:16px; }
        @media (min-width: 1200px) { .qgb { grid-template-columns: 320px minmax(0,1fr); } }
        .qgb-panel { background:var(--qgb-card); border:1px solid var(--qgb-border); border-radius:12px; padding:16px; }
        /* Vehicle cards stay visible while the order list scrolls, so rows can always be dropped on them. */
        .qgb-table tr.is-checked td { background:rgba(37,99,235,.08); }
        .qgb-title { font-size:12px; font-weight:700; letter-spacing:.06em; text-transform:uppercase; color:var(--qgb-muted); margin-bottom:12px; }
        .qgb-label { display:flex; flex-direction:column; gap:4px; min-width:0; font-size:12px; font-weight:500; color:var(--qgb-muted); }
        .qgb-input { width:100%; border:1px solid var(--qgb-border); background:transparent; border-radius:8px; padding:7px 10px; font-size:14px; color:inherit; }
        .qgb-input:focus { outline:2px solid var(--primary-500); outline-offset:-1px; }
        .dark .qgb-input option { background:var(--gray-900); }
        .qgb-filters { display:grid; grid-template-columns:repeat(auto-fill,minmax(150px,1fr)); gap:10px; align-items:end; }
        .qgb-btn { display:inline-flex; align-items:center; gap:6px; border-radius:8px; padding:7px 14px; font-size:13px; font-weight:600; cursor:pointer; border:1px solid var(--qgb-border); background:transparent; color:inherit; }
        .qgb-btn:disabled { opacity:.5; cursor:not-allowed; }
        .qgb-btn-primary { background:var(--primary-600); border-color:var(--primary-600); color:#fff; }
        .qgb-btn-success { background:#059669; border-color:#059669; color:#fff; }
        /* Selected vehicles: 1 card full width, 2 side by side, 3 per row; the truck image scales with the card. */
        .qgb-empty-cards { display:flex; align-items:center; gap:10px; padding:14px 16px; border:1px dashed var(--qgb-border); border-radius:12px; color:var(--qgb-muted); font-size:13px; }
        .qgb-cards { display:grid; grid-template-columns:repeat(var(--n, 1), minmax(0, 1fr)); gap:12px; }
        @media (max-width: 900px) { .qgb-cards { grid-template-columns:minmax(0, 1fr); } }
        .qgb-card { min-width:0; border:1px solid var(--qgb-border); border-radius:12px; padding:10px 12px; cursor:pointer; transition:border-color .15s, box-shadow .15s; background:var(--qgb-card); }
        .qgb-card.is-empty { max-width:300px; }
        .qgb-truck { container-type:inline-size; width:100%; margin:4px 0 2px; }
        /* Same height on every card (the widest vehicle, ~3.4:1, still fits); vehicles sit on one ground line. */
        .qgb-truck > .qsl-side { width:auto; max-width:100%; height:min(var(--h, 150px), calc(100cqw / 3.45)); margin:0 auto; }
        .qgb-truck .qsl-crate { animation-duration:.3s; }
        .qgb-crate-ret { outline:2px dashed #ea580c; outline-offset:-2px; }
        .qgb-fill { display:flex; align-items:center; gap:8px; font-size:12px; margin-top:6px; }
        .qgb-fill-bar { flex:1; height:6px; border-radius:999px; background:var(--gray-200); overflow:hidden; min-width:40px; }
        .qgb-fill-bar > span { display:block; height:100%; border-radius:999px; transition:width .3s; }
        .qgb-iconbtn { display:inline-flex; align-items:center; gap:4px; border:1px solid var(--qgb-border); border-radius:7px; padding:3px 7px; font-size:11.5px; font-weight:600; color:var(--qgb-muted); background:var(--qgb-card); }
        .qgb-iconbtn:hover { color:var(--primary-600); border-color:var(--primary-500); }
        .qgb-vlist2 { max-height:420px; overflow:auto; border:1px solid var(--qgb-border); border-radius:10px; margin-top:6px; }
        .qgb-vlist2 .qsl-vehicle:last-child { border-bottom:0; }
        .qgb-vlist2 .qsl-vehicle[aria-pressed="true"] { box-shadow:inset 3px 0 0 var(--qgb-dot, var(--primary-600)); }
        .qgb-check { width:18px; height:18px; flex:none; border-radius:5px; border:1.5px solid var(--gray-300); display:grid; place-items:center; color:#fff; }
        .qsl-vehicle[aria-pressed="true"] .qgb-check { background:var(--qgb-dot, var(--primary-600)); border-color:var(--qgb-dot, var(--primary-600)); }
        .qgb-card.is-active { border-color:#059669; box-shadow:0 0 0 1px #059669 inset; }
        .qgb-card.is-over { border-color:var(--primary-500); box-shadow:0 0 0 2px var(--primary-500) inset; background:var(--qgb-soft); }
        .qgb-kv { display:grid; grid-template-columns:auto 1fr; gap:2px 8px; font-size:12px; }
        .qgb-kv span:nth-child(odd) { color:var(--qgb-muted); }
        .qgb-kv span:nth-child(even) { text-align:right; font-weight:600; }
        .qgb-badge { display:inline-flex; align-items:center; border-radius:6px; padding:1px 6px; font-size:11px; font-weight:700; }
        .qgb-table-wrap { overflow:auto; max-height:560px; border-top:1px solid var(--qgb-border); }
        .qgb-table { width:100%; border-collapse:collapse; font-size:13px; }
        .qgb-table th { position:sticky; top:0; background:var(--qgb-card); text-align:left; font-size:11px; text-transform:uppercase; color:var(--qgb-muted); padding:8px; border-bottom:1px solid var(--qgb-border); white-space:nowrap; z-index:1; }
        .qgb-table td { padding:7px 8px; border-bottom:1px solid var(--qgb-border); white-space:nowrap; }
        .qgb-table tr[draggable="true"] { cursor:grab; }
        .qgb-table tr:hover td { background:var(--qgb-soft); }
        .qgb-num { text-align:right !important; font-variant-numeric:tabular-nums; }
        .qgb-sum { display:grid; grid-template-columns:1fr 1fr; gap:8px; }
        .qgb-sum div { border-radius:10px; padding:10px; text-align:center; background:var(--qgb-soft); }
        .qgb-sum b { display:block; font-size:18px; }
        .qgb-sum small { color:var(--qgb-muted); font-size:11px; }
        .qgb-modal { position:fixed; inset:0; z-index:60; background:rgba(9,9,11,.55); display:flex; align-items:center; justify-content:center; padding:16px; }
        .qgb-modal > div { width:100%; max-width:760px; max-height:85vh; overflow:auto; background:var(--qgb-card); border:1px solid var(--qgb-border); border-radius:12px; padding:20px; }
        .qgb-muted { color:var(--qgb-muted); font-size:12px; }
    </style>

    <div x-data="qslGroupBuilder(@js($this->bootData()))" class="qgb" x-cloak>
        {{-- Left: group header --}}
        <div style="display:flex;flex-direction:column;gap:16px">
            <div class="qgb-panel">
                <div class="qgb-title">{{ __('Qrup məlumatları') }}</div>
                <template x-if="boot.target">
                    <p class="qgb-muted" style="margin-bottom:10px">{{ __('Seçilən sifarişlər bu qrupa əlavə olunacaq:') }} <b x-text="boot.target.number"></b></p>
                </template>
                <div style="display:grid;grid-template-columns:minmax(0,1fr);gap:12px">
                    <label class="qgb-label">{{ __('Region') }}
                        <select class="qgb-input" x-model.number="header.region_id" @change="regionChanged()" :disabled="!!boot.target">
                            <option :value="null">{{ __('Bütün regionlar') }}</option>
                            <template x-for="r in boot.regions" :key="r.id">
                                <option :value="r.id" x-text="`${r.name} (${r.code})`" :selected="r.id === header.region_id"></option>
                            </template>
                        </select>
                    </label>
                    <template x-if="!boot.target">
                        <div style="display:grid;grid-template-columns:minmax(0,1fr) 80px;gap:10px">
                            <label class="qgb-label">{{ __('Tarix') }}
                                <input type="date" class="qgb-input" x-model="header.date">
                            </label>
                            <label class="qgb-label">{{ __('Reys №') }}
                                <select class="qgb-input" x-model.number="header.reys_no">
                                    <template x-for="n in [1,2,3,4,5]" :key="n"><option :value="n" x-text="n" :selected="n === header.reys_no"></option></template>
                                </select>
                            </label>
                        </div>
                    </template>
                    <template x-if="!boot.target">
                        <label class="qgb-label">{{ __('Sürücü (default)') }}
                            <select class="qgb-input" x-model.number="header.driver_id">
                                <option :value="null">—</option>
                                <template x-for="d in boot.drivers" :key="d.id">
                                    <option :value="d.id" x-text="`${d.code} · ${d.name}`" :selected="d.id === header.driver_id"></option>
                                </template>
                            </select>
                        </label>
                    </template>
                    <template x-if="!boot.target">
                        <div class="qgb-label">{{ __('Maşınlar') }}
                            <span class="qgb-muted" style="font-weight:400">{{ __('Maşına klikləyin — seçilir və sağda görünür. Bir neçə maşın seçilə bilər, hər maşın üçün ayrıca qrup yaranır.') }}</span>
                            <label class="qsl-search" style="height:34px;margin-top:4px">
                                <x-filament::icon icon="heroicon-o-magnifying-glass" style="width:15px;height:15px" />
                                <input type="search" x-model="vehicleSearch" placeholder="{{ __('Nömrə, marka və ya sürücü...') }}" aria-label="{{ __('Maşın axtar') }}">
                            </label>
                            <div class="qgb-vlist2">
                                <template x-for="v in regionVehicles" :key="v.id">
                                    <button type="button" class="qsl-vehicle" :aria-pressed="selectedVehicles.includes(v.id) ? 'true' : 'false'"
                                            :style="selectedVehicles.includes(v.id) ? `--qgb-dot:${color(v.id)}` : ''" @click="toggleVehicle(v.id)">
                                        <span class="qgb-check" aria-hidden="true"><x-filament::icon icon="heroicon-m-check" style="width:13px;height:13px" /></span>
                                        <span class="qsl-vehicle-img"><img :src="v.image" alt="" loading="lazy"></span>
                                        <span style="flex:1;min-width:0;display:flex;flex-direction:column;gap:1px">
                                            <span style="display:flex;justify-content:space-between;gap:6px;align-items:baseline">
                                                <b class="qsl-vplate" x-text="v.plate"></b>
                                                <span class="qgb-muted" style="font-size:11px;white-space:nowrap" x-text="`${fmt(v.kg)} kq`"></span>
                                            </span>
                                            <span class="qgb-muted" style="font-size:11.5px;white-space:nowrap;overflow:hidden;text-overflow:ellipsis" x-text="v.name"></span>
                                            <span style="font-size:11.5px;display:flex;gap:4px;align-items:center;white-space:nowrap;overflow:hidden"
                                                  :style="{ color: v.driver ? '' : 'var(--gray-400)' }">
                                                <x-filament::icon icon="heroicon-o-user" style="width:12px;height:12px;flex:none" />
                                                <span style="overflow:hidden;text-overflow:ellipsis" x-text="v.driver || '{{ __('Sürücü təyin edilməyib') }}'"></span>
                                            </span>
                                        </span>
                                    </button>
                                </template>
                                <div class="qgb-muted" style="padding:12px" x-show="regionVehicles.length === 0">{{ __('Uyğun maşın yoxdur.') }}</div>
                            </div>
                        </div>
                    </template>
                    <template x-if="!boot.target">
                        <label class="qgb-label">{{ __('Qeyd') }}
                            <textarea class="qgb-input" rows="3" x-model="header.notes" placeholder="{{ __('Əlavə qeydlər...') }}"></textarea>
                        </label>
                    </template>
                </div>
            </div>

            <div class="qgb-panel">
                <div class="qgb-title">{{ __('Xülasə') }}</div>
                <div class="qgb-sum">
                    <div><b x-text="summary.orders"></b><small>{{ __('Sifariş') }}</small></div>
                    <div><b x-text="summary.returns"></b><small>{{ __('Qaytarma') }}</small></div>
                    <div><b x-text="fmt(summary.kg, 1)"></b><small>{{ __('Çəki, kq') }}</small></div>
                    <div><b x-text="fmt(summary.m3, 2)"></b><small>{{ __('Həcm, m³') }}</small></div>
                    <div><b x-text="fmt(summary.boxes, 0)"></b><small>{{ __('Qutu') }}</small></div>
                    <div><b x-text="fmt(summary.amount, 2)"></b><small>{{ __('Məbləğ') }}</small></div>
                </div>
                <div style="display:flex;gap:8px;margin-top:14px;flex-wrap:wrap">
                    <template x-if="!boot.target">
                        <button type="button" class="qgb-btn" style="flex:1" @click="save(false)" :disabled="saving || !summary.orders && !summary.returns">
                            <x-filament::icon icon="heroicon-o-document-arrow-down" style="width:16px;height:16px" /> {{ __('Qaralama saxla') }}
                        </button>
                    </template>
                    @can('trips.dispatch')
                        <template x-if="!boot.target">
                            <button type="button" class="qgb-btn qgb-btn-success" style="flex:1" @click="save(true)" :disabled="saving || !summary.orders && !summary.returns">
                                <x-filament::icon icon="heroicon-o-check-circle" style="width:16px;height:16px" /> {{ __('Hazır saxla') }}
                            </button>
                        </template>
                    @endcan
                    <template x-if="boot.target">
                        <button type="button" class="qgb-btn qgb-btn-success" style="flex:1" @click="save(false)" :disabled="saving || !summary.orders && !summary.returns">
                            <x-filament::icon icon="heroicon-o-plus" style="width:16px;height:16px" /> {{ __('Qrupa əlavə et') }}
                        </button>
                    </template>
                </div>
            </div>
        </div>

        {{-- Right: selected vehicles, filters, order pool (list or map) --}}
        <div style="display:flex;flex-direction:column;gap:16px;min-width:0">
            <div class="qgb-panel" style="padding:12px 16px">
                <div style="display:flex;justify-content:space-between;align-items:baseline;gap:8px;margin-bottom:8px;flex-wrap:wrap">
                    <div>
                        <div style="font-weight:700">{{ __('Seçilmiş maşınlar') }}</div>
                        <div class="qgb-muted">{{ __('Sifarişi (və ya seçilmiş bir neçəsini) karta sürükləyin, ya da seçib "Seçilənləri əlavə et" basın — aktiv (yaşıl) maşına düşür. Karta iki dəfə klik: sifarişləri.') }}</div>
                    </div>
                    <span class="qgb-muted" x-text="`${selectedVehicles.length} {{ __('maşın seçilib') }}`"></span>
                </div>
                <div class="qgb-empty-cards" x-show="cards.length === 0">
                    <x-filament::icon icon="heroicon-o-truck" style="width:22px;height:22px;flex:none" />
                    <span>{{ __('Soldan maşın seçin — seçilən maşınlar burada real şəkli ilə görünəcək.') }}</span>
                </div>
                <div class="qgb-cards" x-show="cards.length > 0" :style="`--n:${Math.max(1, Math.min(3, cards.length))}`">
                    <template x-for="vid in cards" :key="vid">
                        <div class="qgb-card" :class="{ 'is-active': active === vid && vid !== 0, 'is-over': dragOver === vid, 'is-empty': vid === 0 }"
                             @click="active = vid" @dblclick="modalVehicle = vid"
                             @dragover.prevent="dragOver = vid" @dragleave="dragOver = null" @drop="drop($event, vid)">
                            <div style="display:flex;align-items:center;gap:6px;margin-bottom:4px;min-width:0">
                                <span style="width:10px;height:10px;border-radius:999px;flex:none" :style="`background:${vid === 0 ? '#0f172a' : color(vid)}`"></span>
                                <b style="white-space:nowrap" x-text="vid === 0 ? '{{ __('Maşınsız qrup') }}' : vehicle(vid)?.plate"></b>
                                <span class="qgb-muted" style="white-space:nowrap;overflow:hidden;text-overflow:ellipsis;min-width:0" x-show="vid !== 0" x-text="vehicle(vid)?.name"></span>
                                <span class="qgb-badge" style="background:rgba(5,150,105,.15);color:#059669" x-show="active === vid && vid !== 0">{{ __('AKTİV') }}</span>
                                <span style="flex:1"></span>
                                <button type="button" class="qgb-iconbtn" title="{{ __('Maşına tam bax və sifarişləri') }}" @click.stop="modalVehicle = vid">
                                    <x-filament::icon icon="heroicon-o-arrows-pointing-out" style="width:14px;height:14px" />
                                    <span x-show="cards.length < 3">{{ __('Tam bax') }}</span>
                                </button>
                                <button type="button" class="qgb-iconbtn" title="{{ __('Çıxar') }}" x-show="vid !== 0" @click.stop="removeVehicle(vid)">
                                    <x-filament::icon icon="heroicon-o-x-mark" style="width:14px;height:14px" />
                                </button>
                            </div>
                            <template x-if="vid !== 0">
                                <div>
                                    <select class="qgb-input" style="padding:3px 8px;font-size:12px" x-model.number="drivers[vid]" @click.stop aria-label="{{ __('Sürücü') }}">
                                        <option :value="null" x-text="vehicle(vid)?.driver ? `{{ __('Sürücü') }}: ${vehicle(vid).driver}` : '{{ __('Sürücü: default') }}'"></option>
                                        <template x-for="d in boot.drivers" :key="d.id">
                                            <option :value="d.id" x-text="`${d.code} · ${d.name}`" :selected="d.id === drivers[vid]"></option>
                                        </template>
                                    </select>
                                    <div class="qgb-truck" :style="`--h:${cardHeight}px;--ratio:${vehicle(vid).ratio}`">
                                        @include('filament.app.pages.partials.gb-truck', ['vid' => 'vid'])
                                    </div>
                                    <div class="qgb-fill">
                                        <span class="qgb-fill-bar"><span :style="`width:${Math.min(100, stats(vid).pct)}%;background:${fillColor(stats(vid).pct)}`"></span></span>
                                        <b x-text="`${stats(vid).pct}%`"></b>
                                    </div>
                                    <div class="qgb-muted" style="display:flex;flex-wrap:wrap;gap:2px 10px;margin-top:3px">
                                        <span x-text="`${stats(vid).count} {{ __('sifariş') }}` + (stats(vid).returns ? ` + ${stats(vid).returns} {{ __('qaytarma') }}` : '')"></span>
                                        <span x-text="`${fmt(stats(vid).kg)} / ${fmt(vehicle(vid)?.kg)} kq`"></span>
                                        <span x-text="`${fmt(stats(vid).m3, 2)} m³`"></span>
                                        <span x-text="`${layout(vid).used}/${layout(vid).total} {{ __('palet') }}`"></span>
                                        <span style="color:#059669;font-weight:600" x-text="fmt(stats(vid).amount, 2)"></span>
                                    </div>
                                    <template x-if="stats(vid).pct > 100 || layout(vid).overflow > 0">
                                        <div style="margin-top:4px;font-size:11px;color:#dc2626;font-weight:600">{{ __('Tutum aşılıb!') }}</div>
                                    </template>
                                </div>
                            </template>
                            <template x-if="vid === 0">
                                <div style="display:flex;gap:10px;align-items:center">
                                    <div x-html="truck(vid)" style="flex:none"></div>
                                    <div class="qgb-kv" style="flex:1">
                                        <span>{{ __('Sifariş') }}</span><span x-text="stats(vid).count + (stats(vid).returns ? ' + ' + stats(vid).returns + ' {{ __('qaytarma') }}' : '')"></span>
                                        <span>{{ __('Çəki') }}</span><span x-text="`${fmt(stats(vid).kg)} kq`"></span>
                                        <span>{{ __('Həcm') }}</span><span x-text="`${fmt(stats(vid).m3, 2)} m³`"></span>
                                        <span>{{ __('Məbləğ') }}</span><span style="color:#059669" x-text="fmt(stats(vid).amount, 2)"></span>
                                    </div>
                                </div>
                            </template>
                        </div>
                    </template>
                </div>
            </div>

            <div class="qgb-panel">
                <form class="qgb-filters" @submit.prevent="load()">
                    <div class="qgb-label qsl-dr-field">{{ __('Tarix aralığı') }}
                        @include('filament.app.partials.date-range', [
                            'from' => 'filters.date_from',
                            'to' => 'filters.date_to',
                            'set' => '(a, b) => { filters.date_from = a; filters.date_to = b; load(); }',
                        ])
                    </div>
                    <label class="qgb-label">{{ __('Sifariş tipi') }}
                        <select class="qgb-input" x-model="filters.type">
                            <option value="">{{ __('Hamısı') }}</option>
                            <option value="delivery">{{ __('Sifariş') }}</option>
                            <option value="return">{{ __('Qaytarma') }}</option>
                        </select>
                    </label>
                    <label class="qgb-label">{{ __('Zona') }}
                        <select class="qgb-input" x-model="filters.zone_id">
                            <option value="">{{ __('Hamısı') }}</option>
                            <template x-for="z in boot.zones" :key="z.id"><option :value="z.id" x-text="z.name"></option></template>
                        </select>
                    </label>
                    <label class="qgb-label">{{ __('Sənəd №') }}<input class="qgb-input" x-model="filters.document" placeholder="{{ __('Sifariş və ya təhvil-təslim №') }}" title="{{ __('Sifariş və ya təhvil-təslim sənədi nömrəsi') }}"></label>
                    <label class="qgb-label">{{ __('Sat. nüm. kodu') }}<input class="qgb-input" x-model="filters.salesman"></label>
                    <label class="qgb-label">{{ __('Ziyarət günü') }}
                        <select class="qgb-input" x-model="filters.visit_day">
                            <option value="">{{ __('Hamısı') }}</option>
                            @foreach (\App\Filament\App\Resources\Zones\ZoneResource::DAYS as $n => $label)
                                <option value="{{ $n }}">{{ $n }} · {{ $label }}</option>
                            @endforeach
                        </select>
                    </label>
                    <label class="qgb-label">{{ __('Müştəri') }}<input class="qgb-input" x-model="filters.customer" placeholder="{{ __('Ad və ya kod') }}"></label>
                    <label class="qgb-label">{{ __('Rayon') }}<input class="qgb-input" x-model="filters.district"></label>
                    <div style="display:flex;gap:8px">
                        <button type="submit" class="qgb-btn qgb-btn-primary" :disabled="loading">
                            <x-filament::icon icon="heroicon-o-magnifying-glass" style="width:16px;height:16px" /> {{ __('Axtar') }}
                        </button>
                        <button type="button" class="qgb-btn" @click="resetFilters()" title="{{ __('Təmizlə') }}">
                            <x-filament::icon icon="heroicon-o-x-mark" style="width:16px;height:16px" />
                        </button>
                    </div>
                </form>
            </div>

            <div class="qgb-panel" style="padding:0" @dragover.prevent @drop="dropToPool($event)">
                <div style="display:flex;align-items:center;gap:10px;padding:12px 16px;flex-wrap:wrap">
                    <b style="flex:1">{{ __('Mövcud sifarişlər') }} <span class="qgb-muted" x-text="`(${pool.length})`"></span>
                        <span class="qgb-muted" x-show="loading">{{ __('yüklənir...') }}</span></b>
                    <label style="display:flex;align-items:center;gap:6px;font-size:13px">
                        <input type="checkbox" @change="toggleAll($event)" :checked="pool.length > 0 && checked.length === pool.length"> {{ __('Hamısını seç') }}
                    </label>
                    <button type="button" class="qgb-btn" x-show="poolView === 'list'" @click="setPoolView('map')">
                        <x-filament::icon icon="heroicon-o-map" style="width:16px;height:16px" /> {{ __('Xəritə ilə bax') }}
                    </button>
                    <button type="button" class="qgb-btn" x-show="poolView === 'map'" x-cloak @click="setPoolView('list')">
                        <x-filament::icon icon="heroicon-o-list-bullet" style="width:16px;height:16px" /> {{ __('Siyahı ilə bax') }}
                    </button>
                    <button type="button" class="qgb-btn qgb-btn-success" @click="addChecked()" :disabled="!checked.length">
                        <x-filament::icon icon="heroicon-o-plus" style="width:16px;height:16px" />
                        <span x-text="`{{ __('Seçilənləri əlavə et') }} (${checked.length})`"></span>
                    </button>
                </div>
                <div class="qgb-table-wrap" x-show="poolView === 'list'">
                    <table class="qgb-table">
                        <thead>
                        <tr>
                            <th></th><th>{{ __('Tip') }}</th><th>{{ __('Sənəd №') }}</th><th>{{ __('Təhvil-təslim sənədi №') }}</th><th>{{ __('Tarix') }}</th>
                            <th>{{ __('Müştəri') }}</th><th>{{ __('Sat. nüm.') }}</th><th>{{ __('Rayon') }}</th><th>{{ __('Zona') }}</th><th>{{ __('Ziyarət') }}</th>
                            <th class="qgb-num">{{ __('Çəki') }}</th><th class="qgb-num">{{ __('Həcm') }}</th><th class="qgb-num">{{ __('Qutu') }}</th><th class="qgb-num">{{ __('Məbləğ') }}</th>
                        </tr>
                        </thead>
                        <tbody>
                        <template x-for="o in pool" :key="o.id">
                            <tr draggable="true" :class="{ 'is-checked': checked.includes(o.id) }"
                                @dragstart="dragStart($event, o.id)" @dblclick="openDetail(o.id)"
                                @click="$event.target.closest('input,button,select,a') || toggleCheck(o.id)">
                                <td><input type="checkbox" :value="o.id" x-model.number="checked" @click.stop draggable="false" style="cursor:pointer;width:16px;height:16px"></td>
                                <td>
                                    <span class="qgb-badge" :style="o.type === 'return' ? 'background:rgba(234,88,12,.15);color:#ea580c' : 'background:rgba(5,150,105,.15);color:#059669'"
                                          x-text="o.type === 'return' ? '{{ __('Qaytarma') }}' : '{{ __('Sifariş') }}'"></span>
                                    <span class="qgb-badge" style="background:rgba(217,119,6,.15);color:#d97706" x-show="o.retry">{{ __('təkrar') }}</span>
                                </td>
                                <td style="font-family:ui-monospace,monospace" x-text="o.number"></td>
                                <td style="font-family:ui-monospace,monospace;color:#059669" x-text="o.waybill || '—'"></td>
                                <td x-text="o.date"></td>
                                <td style="white-space:normal;min-width:180px">
                                    <span x-text="o.customer"></span>
                                    <span class="qgb-muted" x-show="o.lat === null" style="color:#dc2626">· {{ __('koordinat yoxdur') }}</span>
                                </td>
                                <td x-text="o.salesman || '—'"></td>
                                <td x-text="o.district || '—'"></td>
                                <td><span style="display:inline-block;width:8px;height:8px;border-radius:999px;margin-right:4px" :style="`background:${o.color}`"></span><span x-text="o.zone || '—'"></span></td>
                                <td x-text="o.visit || '—'"></td>
                                <td class="qgb-num" x-text="fmt(o.kg, 1)"></td>
                                <td class="qgb-num" x-text="fmt(o.m3, 3)"></td>
                                <td class="qgb-num" x-text="fmt(o.boxes, 0)"></td>
                                <td class="qgb-num" x-text="fmt(o.amount, 2)"></td>
                            </tr>
                        </template>
                        <tr x-show="!loading && pool.length === 0"><td colspan="14" class="qgb-muted" style="text-align:center;padding:24px">{{ __('Filtrə uyğun planlanmamış sifariş yoxdur.') }}</td></tr>
                        </tbody>
                    </table>
                </div>

                <div class="qgb-mapview" x-show="poolView === 'map'" x-cloak>
                    <div wire:ignore class="qgb-map"><div x-ref="map" style="height:100%;width:100%"></div></div>
                    <div class="qgb-map-tools">
                        <button type="button" class="qgb-map-btn" :class="{ 'is-on': areaSelect }" @click="toggleArea()"
                                title="{{ __('Xəritədə düzbucaqlı çəkin — içindəki bütün sifarişlər seçilir') }}">
                            <x-filament::icon icon="heroicon-o-viewfinder-circle" style="width:16px;height:16px" />
                            <span x-text="areaSelect ? '{{ __('Sahəni çəkin...') }}' : '{{ __('Sahə ilə seç') }}'"></span>
                        </button>
                        <button type="button" class="qgb-map-btn" @click="fitMap()" title="{{ __('Bütün sifarişləri göstər') }}">
                            <x-filament::icon icon="heroicon-o-arrows-pointing-out" style="width:16px;height:16px" />
                        </button>
                        <button type="button" class="qgb-map-btn" x-show="checked.length" @click="checked = []">
                            <x-filament::icon icon="heroicon-o-x-mark" style="width:16px;height:16px" /> {{ __('Seçimi təmizlə') }}
                        </button>
                    </div>
                    <div class="qgb-map-sum" x-show="checkedSummary.count">
                        <b x-text="`${checkedSummary.count} {{ __('sifariş seçilib') }}`"></b>
                        <span x-text="`${fmt(checkedSummary.kg, 1)} kq · ${fmt(checkedSummary.amount, 2)} ₼`"></span>
                        <button type="button" class="qgb-btn qgb-btn-success" @click="addChecked()">
                            <x-filament::icon icon="heroicon-o-plus" style="width:15px;height:15px" />
                            <span x-text="active ? `${vehicle(active)?.plate} {{ __('maşınına yüklə') }}` : '{{ __('Yüklə') }}'"></span>
                        </button>
                    </div>
                    <div class="qgb-map-legend">
                        <span><i class="qgb-lg-pin"></i>{{ __('Sifariş — klik: seç') }}</span>
                        <span><i class="qgb-lg-cl">5</i>{{ __('Yaxın sifarişlər — klik: yaxınlaşdır') }}</span>
                        <span><i class="qgb-lg-pin" style="box-shadow:inset 3px 0 0 #ea580c"></i>{{ __('Qaytarma') }}</span>
                        <span><i class="qgb-lg-dot"></i>{{ __('Maşına yüklənib') }}</span>
                        <span x-show="unmappedCount" style="color:#dc2626" x-text="`${unmappedCount} {{ __('sifarişin koordinatı yoxdur') }}`"></span>
                    </div>
                </div>
            </div>
        </div>

        {{-- Vehicle orders modal --}}
        <template x-if="modalVehicle !== null">
            <div class="qgb-modal" @click.self="modalVehicle = null" @keydown.escape.window="modalVehicle = null">
                <div style="max-width:1000px">
                    <div style="display:flex;align-items:center;gap:8px;margin-bottom:12px">
                        <b style="font-size:16px;flex:1">
                            <span x-text="modalVehicle === 0 ? '{{ __('Maşınsız qrup') }}' : vehicle(modalVehicle)?.plate"></span>
                            <span class="qgb-muted" style="font-weight:500" x-show="modalVehicle !== 0" x-text="`${vehicle(modalVehicle)?.name || ''}${vehicle(modalVehicle)?.driver ? ' · ' + vehicle(modalVehicle).driver : ''}`"></span>
                        </b>
                        <span class="qgb-muted" x-text="`{{ __('Doluluq') }}: ${stats(modalVehicle).pctKg}% kq · ${stats(modalVehicle).pctM3}% m³`"></span>
                        <button type="button" class="qgb-btn" style="padding:4px 8px" @click="modalVehicle = null"><x-filament::icon icon="heroicon-o-x-mark" style="width:16px;height:16px" /></button>
                    </div>
                    <template x-if="modalVehicle !== 0 && vehicle(modalVehicle)">
                        <div style="margin-bottom:14px">
                            <div class="qgb-truck" :style="`--h:300px;--ratio:${vehicle(modalVehicle).ratio}`">
                                @include('filament.app.pages.partials.gb-truck', ['vid' => 'modalVehicle'])
                            </div>
                            <div class="qgb-fill" style="max-width:520px;margin:10px auto 0">
                                <span class="qgb-fill-bar"><span :style="`width:${Math.min(100, stats(modalVehicle).pct)}%;background:${fillColor(stats(modalVehicle).pct)}`"></span></span>
                                <b x-text="`${stats(modalVehicle).pct}%`"></b>
                                <span class="qgb-muted" x-text="`${fmt(stats(modalVehicle).kg)} / ${fmt(vehicle(modalVehicle).kg)} kq · ${fmt(stats(modalVehicle).m3, 2)} m³ · ${layout(modalVehicle).used}/${layout(modalVehicle).total} {{ __('palet yeri') }}`"></span>
                            </div>
                        </div>
                    </template>
                    <table class="qgb-table">
                        <thead><tr><th>{{ __('Sənəd №') }}</th><th>{{ __('Müştəri') }}</th><th class="qgb-num">{{ __('Çəki') }}</th><th class="qgb-num">{{ __('Məbləğ') }}</th><th>{{ __('Köçür') }}</th><th></th></tr></thead>
                        <tbody>
                        <template x-for="o in ordersOf(modalVehicle)" :key="o.id">
                            <tr>
                                <td style="font-family:ui-monospace,monospace" x-text="o.number"></td>
                                <td style="white-space:normal" x-text="o.customer"></td>
                                <td class="qgb-num" x-text="fmt(o.kg, 1)"></td>
                                <td class="qgb-num" x-text="fmt(o.amount, 2)"></td>
                                <td>
                                    <select class="qgb-input" style="padding:3px 6px;font-size:12px" @change="assign([o.id], Number($event.target.value))">
                                        <option value="">—</option>
                                        <template x-for="v in selectedVehicles.filter((x) => x !== modalVehicle)" :key="v">
                                            <option :value="v" x-text="vehicle(v)?.plate"></option>
                                        </template>
                                    </select>
                                </td>
                                <td><button type="button" style="color:#dc2626" @click="unassign(o.id)" title="{{ __('Çıxar') }}"><x-filament::icon icon="heroicon-o-trash" style="width:16px;height:16px" /></button></td>
                            </tr>
                        </template>
                        <tr x-show="ordersOf(modalVehicle).length === 0"><td colspan="6" class="qgb-muted" style="text-align:center;padding:16px">{{ __('Sifariş yoxdur.') }}</td></tr>
                        </tbody>
                    </table>
                </div>
            </div>
        </template>

        {{-- Order lines modal --}}
        <template x-if="detail !== null">
            <div class="qgb-modal" @click.self="detail = null" @keydown.escape.window="detail = null">
                <div>
                    <template x-if="detail.loading"><p class="qgb-muted">{{ __('yüklənir...') }}</p></template>
                    <template x-if="!detail.loading">
                        <div>
                            <div style="display:flex;align-items:start;gap:8px;margin-bottom:12px">
                                <div style="flex:1">
                                    <b style="font-size:16px" x-text="detail.number"></b>
                                    <div class="qgb-muted" x-text="`${detail.customer || ''} · ${detail.address || ''}`"></div>
                                </div>
                                <button type="button" class="qgb-btn" style="padding:4px 8px" @click="detail = null"><x-filament::icon icon="heroicon-o-x-mark" style="width:16px;height:16px" /></button>
                            </div>
                            <table class="qgb-table">
                                <thead><tr><th>{{ __('Kod') }}</th><th>{{ __('Məhsul') }}</th><th class="qgb-num">{{ __('Miqdar') }}</th><th>{{ __('Vahid') }}</th><th class="qgb-num">{{ __('Qutu') }}</th><th class="qgb-num">{{ __('Kq') }}</th><th class="qgb-num">{{ __('Məbləğ') }}</th></tr></thead>
                                <tbody>
                                <template x-for="(l, i) in detail.lines" :key="i">
                                    <tr>
                                        <td x-text="l.sku"></td><td style="white-space:normal" x-text="l.name"></td>
                                        <td class="qgb-num" x-text="fmt(l.qty, 2)"></td><td x-text="l.unit"></td>
                                        <td class="qgb-num" x-text="fmt(l.boxes, 1)"></td><td class="qgb-num" x-text="fmt(l.kg, 2)"></td><td class="qgb-num" x-text="fmt(l.amount, 2)"></td>
                                    </tr>
                                </template>
                                </tbody>
                            </table>
                        </div>
                    </template>
                </div>
            </div>
        </template>
    </div>
</x-filament-panels::page>
