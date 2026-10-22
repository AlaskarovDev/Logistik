<x-filament-panels::page>
    <style>
        .qzw { --qzw-border: var(--gray-200); --qzw-muted: var(--gray-500); --qzw-soft: var(--gray-50); --qzw-card: #fff; }
        .dark .qzw { --qzw-border: rgba(255,255,255,.1); --qzw-muted: var(--gray-400); --qzw-soft: rgba(255,255,255,.04); --qzw-card: var(--gray-900); }
        .qzw-steps { display:flex; align-items:center; gap:8px; flex-wrap:wrap; margin-bottom:16px; }
        .qzw-step { border-radius:8px; padding:6px 12px; font-size:13px; font-weight:600; background:var(--qzw-soft); color:var(--qzw-muted); border:1px solid var(--qzw-border); }
        .qzw-step.is-on { background:rgba(5,150,105,.12); color:#059669; border-color:rgba(5,150,105,.35); }
        .qzw-grid { display:grid; grid-template-columns:minmax(0,1fr); gap:16px; }
        @media (min-width: 1100px) { .qzw-grid { grid-template-columns:minmax(0,2fr) minmax(320px,1fr); } }
        .qzw-panel { background:var(--qzw-card); border:1px solid var(--qzw-border); border-radius:12px; padding:16px; }
        .qzw-input { width:100%; border:1px solid var(--qzw-border); background:transparent; border-radius:8px; padding:7px 10px; font-size:14px; color:inherit; }
        .dark .qzw-input option { background:var(--gray-900); }
        .qzw-row { display:flex; align-items:center; justify-content:space-between; gap:8px; width:100%; padding:8px 10px; border-radius:8px; font-size:14px; text-align:left; cursor:pointer; }
        .qzw-row:hover { background:var(--qzw-soft); }
        .qzw-chip { display:inline-flex; border-radius:6px; padding:1px 7px; font-size:11px; font-weight:700; }
        .qzw-h { font-size:11px; font-weight:700; text-transform:uppercase; letter-spacing:.06em; color:var(--qzw-muted); margin:10px 0 4px; }
        .qzw-btn { display:inline-flex; align-items:center; justify-content:center; gap:6px; border-radius:8px; padding:7px 12px; font-size:13px; font-weight:600; border:1px solid var(--qzw-border); cursor:pointer; background:transparent; color:inherit; }
        .qzw-btn:disabled { opacity:.5; cursor:not-allowed; }
        .qzw-btn.is-on { background:var(--primary-600); border-color:var(--primary-600); color:#fff; }
        .qzw-btn-success { background:#059669; border-color:#059669; color:#fff; }
        .qzw-list { max-height:420px; overflow:auto; }
        .qzw-muted { color:var(--qzw-muted); font-size:12px; }
        .qzw-map-wrap { position:relative; height:680px; border-radius:12px; overflow:hidden; border:1px solid var(--qzw-border); }
        .qzw-overlay { position:absolute; inset:0; z-index:5; display:flex; align-items:center; justify-content:center; background:rgba(255,255,255,.6); font-weight:600; color:#0f172a; }
        .qzw-toast { position:absolute; left:50%; bottom:16px; transform:translateX(-50%); z-index:6; background:#0f172a; color:#fff; padding:8px 14px; border-radius:8px; font-size:13px; max-width:90%; box-shadow:0 4px 12px rgba(0,0,0,.3); }
        .qzw-label { background:none !important; border:none !important; font:600 10px/1.1 system-ui; color:#334155; text-shadow:0 0 3px #fff, 0 0 3px #fff; white-space:nowrap; transform:translate(-50%,-50%); pointer-events:none; }
        .qzw-label-major { font-size:12px; font-weight:800; color:#0f172a; }
        .qzw-swatch { width:24px; height:24px; border-radius:999px; cursor:pointer; border:2px solid transparent; }
        .qzw-swatch.is-on { border-color:var(--gray-950); box-shadow:0 0 0 2px #fff inset; }
        .dark .qzw-swatch.is-on { border-color:#fff; }
    </style>

    <div class="qzw" x-data="qslZoneWizard(@js($this->bootData()))">
        <div class="qzw-steps">
            <span class="qzw-step" :class="{ 'is-on': step >= 1 }">1. {{ __('Şəhər seçimi') }}</span>
            <x-filament::icon icon="heroicon-m-chevron-right" style="width:16px;height:16px;opacity:.5" />
            <span class="qzw-step" :class="{ 'is-on': step >= 2 }">2. {{ __('Sahə seçimi / çəkimi') }}</span>
            <x-filament::icon icon="heroicon-m-chevron-right" style="width:16px;height:16px;opacity:.5" />
            <span class="qzw-step" :class="{ 'is-on': step >= 3 }">3. {{ __('Sürücü / maşın') }}</span>
            <span style="flex:1"></span>
            <template x-if="view === 'city'">
                <button type="button" class="qzw-btn" @click="backToCountry()">
                    <x-filament::icon icon="heroicon-o-arrow-left" style="width:16px;height:16px" /> {{ __('Ölkə xəritəsi') }}
                </button>
            </template>
        </div>

        <div class="qzw-grid">
            <div>
                <template x-if="view === 'city' && boot.canEdit">
                    <div style="display:flex;gap:8px;flex-wrap:wrap;margin-bottom:10px;align-items:center">
                        <div style="display:flex;gap:4px">
                            <button type="button" class="qzw-btn" :class="{ 'is-on': mode === 'units' }" @click="setMode('units')" :disabled="!unitCounts.rayon && !unitCounts.yer">{{ __('İnzibati vahidlər') }}</button>
                            <button type="button" class="qzw-btn" :class="{ 'is-on': mode === 'draw' }" @click="setMode('draw')">✏️ {{ __('Əl ilə çək') }}</button>
                        </div>
                        <template x-if="mode === 'units'">
                            <div style="display:flex;gap:4px">
                                <button type="button" class="qzw-btn" :class="{ 'is-on': level === 'rayon' }" @click="setLevel('rayon')" :disabled="!unitCounts.rayon">🏙️ {{ __('Rayonlar') }} <span x-text="unitCounts.rayon"></span></button>
                                <button type="button" class="qzw-btn" :class="{ 'is-on': level === 'yer' }" @click="setLevel('yer')" :disabled="!unitCounts.yer">🏘️ {{ __('Qəsəbə · kənd') }} <span x-text="unitCounts.yer"></span></button>
                            </div>
                        </template>
                        <span class="qzw-muted" x-text="mode === 'draw' ? '{{ __('Xəritədə basıb-saxlayaraq sərhəd çəkin') }}' : '{{ __('Ərazilərin üstünə klikləyin (bir neçəsi olar)') }}'"></span>
                    </div>
                </template>
                <div class="qzw-map-wrap" wire:ignore>
                    <div x-ref="map" style="height:100%;width:100%"></div>
                    <div class="qzw-overlay" x-show="loading" x-cloak><span x-text="loading"></span></div>
                    <div class="qzw-toast" x-show="message" x-cloak x-transition x-text="message"></div>
                </div>
            </div>

            <div style="display:flex;flex-direction:column;gap:16px">
                {{-- Step 1: city list --}}
                <template x-if="view === 'country'">
                    <div class="qzw-panel">
                        <div style="font-weight:700;margin-bottom:8px">{{ __('Şəhər seçin') }}</div>
                        <input type="search" class="qzw-input" x-model="citySearch" placeholder="{{ __('Şəhər və ya rayon axtar...') }}">
                        <div class="qzw-list" style="margin-top:8px">
                            <template x-if="cityMatches('city').length"><div class="qzw-h">{{ __('Şəhərlər') }}</div></template>
                            <template x-for="c in cityMatches('city')" :key="c.osm_id">
                                <button type="button" class="qzw-row" @click="selectCity(c)">
                                    <span x-text="c.short"></span>
                                    <span style="display:flex;gap:4px">
                                        <span class="qzw-chip" style="background:rgba(99,102,241,.15);color:#6366f1" x-show="zonesInCity(c.osm_id)" x-text="zonesInCity(c.osm_id) + ' {{ __('zona') }}'"></span>
                                        <span class="qzw-chip" style="background:rgba(245,158,11,.15);color:#d97706">{{ __('şəhər') }}</span>
                                    </span>
                                </button>
                            </template>
                            <template x-if="cityMatches('district').length"><div class="qzw-h">{{ __('Rayonlar') }}</div></template>
                            <template x-for="c in cityMatches('district')" :key="c.osm_id">
                                <button type="button" class="qzw-row" @click="selectCity(c)">
                                    <span x-text="c.short"></span>
                                    <span style="display:flex;gap:4px">
                                        <span class="qzw-chip" style="background:rgba(99,102,241,.15);color:#6366f1" x-show="zonesInCity(c.osm_id)" x-text="zonesInCity(c.osm_id) + ' {{ __('zona') }}'"></span>
                                        <span class="qzw-chip" style="background:var(--qzw-soft);color:var(--qzw-muted)">{{ __('rayon') }}</span>
                                    </span>
                                </button>
                            </template>
                        </div>
                    </div>
                </template>

                {{-- Step 2/3: zone builder --}}
                <template x-if="view === 'city' && boot.canEdit">
                    <div class="qzw-panel">
                        <div style="display:flex;align-items:center;justify-content:space-between;margin-bottom:8px">
                            <b x-text="(editingId ? '{{ __('Zonanı redaktə et') }}' : '{{ __('Yeni zona') }}') + ' — ' + (city?.short || '')"></b>
                            <template x-if="editingId || hasArea">
                                <button type="button" class="qzw-muted" @click="resetForm()">{{ __('Ləğv et') }}</button>
                            </template>
                        </div>

                        <div class="qzw-h">{{ __('Seçilmiş ərazi') }}</div>
                        <template x-if="mode === 'units'">
                            <div style="display:flex;flex-direction:column;gap:4px;max-height:150px;overflow:auto">
                                <template x-for="f in selectedUnits" :key="f.properties.osm_type + f.properties.osm_id">
                                    <div style="display:flex;justify-content:space-between;align-items:center;padding:4px 8px;border-radius:6px;background:var(--qzw-soft);font-size:13px">
                                        <span x-text="f.properties.name"></span>
                                        <span class="qzw-chip" :style="`background:${kindColor[f.properties.kind]}22;color:${kindColor[f.properties.kind]}`" x-text="kindLabel[f.properties.kind]"></span>
                                    </div>
                                </template>
                                <p class="qzw-muted" x-show="!selectedUnits.length" x-text="editingId ? '{{ __('Sərhəd dəyişməyəcək — yeni ərazi seçsəniz əvəz olunacaq') }}' : '{{ __('Xəritədən ərazi seçin') }}'"></p>
                            </div>
                        </template>
                        <template x-if="mode === 'draw'">
                            <p class="qzw-muted" x-text="drawn ? '✏️ {{ __('Çəkilmiş sahə hazırdır') }}' : '{{ __('Xəritədə basıb-saxlayaraq sərhəd çəkin') }}'"></p>
                        </template>

                        <div style="display:grid;gap:10px;margin-top:12px">
                            <div style="display:grid;grid-template-columns:2fr 1fr;gap:8px">
                                <input class="qzw-input" x-model="form.name" placeholder="{{ __('Zona adı') }}" @focus="step = Math.max(step, 3)">
                                <input class="qzw-input" x-model="form.code" placeholder="{{ __('Kod (avto)') }}">
                            </div>
                            <div style="display:flex;gap:6px;align-items:center;flex-wrap:wrap">
                                <template x-for="c in palette" :key="c">
                                    <span class="qzw-swatch" :class="{ 'is-on': form.color === c }" :style="`background:${c}`" @click="recolor(c)"></span>
                                </template>
                            </div>
                            <select class="qzw-input" x-model.number="form.warehouse_id">
                                <option :value="null">{{ __('Anbar seçin') }}</option>
                                <template x-for="w in boot.warehouses" :key="w.id"><option :value="w.id" x-text="w.name" :selected="w.id === form.warehouse_id"></option></template>
                            </select>
                            <div>
                                <div class="qzw-h" style="margin-top:0">{{ __('Çatdırılma günləri') }}</div>
                                <div style="display:flex;gap:4px;flex-wrap:wrap">
                                    <template x-for="(label, d) in boot.days" :key="d">
                                        <button type="button" class="qzw-btn" style="padding:4px 8px" :class="{ 'is-on': form.delivery_days.includes(Number(d)) }" @click="toggleDay(Number(d))" x-text="label"></button>
                                    </template>
                                </div>
                            </div>

                            <div>
                                <div style="display:flex;gap:4px;margin-bottom:6px">
                                    <button type="button" class="qzw-btn" style="flex:1" :class="{ 'is-on': resTab === 'drivers' }" @click="resTab = 'drivers'; step = 3">{{ __('Sürücülər') }} <span x-text="pickedDrivers.length"></span></button>
                                    <button type="button" class="qzw-btn" style="flex:1" :class="{ 'is-on': resTab === 'vehicles' }" @click="resTab = 'vehicles'; step = 3">{{ __('Maşınlar') }} <span x-text="pickedVehicles.length"></span></button>
                                </div>
                                <input type="search" class="qzw-input" x-model="resSearch" placeholder="{{ __('Axtar...') }}">
                                <div style="max-height:180px;overflow:auto;margin-top:6px;border:1px solid var(--qzw-border);border-radius:8px">
                                    <template x-for="r in resList()" :key="resTab + r.id">
                                        <label class="qzw-row" style="border-radius:0">
                                            <span><b x-text="r.title"></b> <span class="qzw-muted" x-text="r.sub"></span></span>
                                            <input type="checkbox" :checked="isPicked(r.id)" @change="togglePick(r.id)">
                                        </label>
                                    </template>
                                </div>
                                <div style="display:flex;gap:4px;flex-wrap:wrap;margin-top:6px">
                                    <template x-for="id in pickedDrivers" :key="'d' + id"><span class="qzw-chip" style="background:rgba(16,185,129,.15);color:#059669" x-text="'👤 ' + driverName(id)"></span></template>
                                    <template x-for="id in pickedVehicles" :key="'v' + id"><span class="qzw-chip" style="background:rgba(99,102,241,.15);color:#6366f1" x-text="'🚚 ' + vehiclePlate(id)"></span></template>
                                </div>
                            </div>

                            <button type="button" class="qzw-btn qzw-btn-success" @click="save()" :disabled="saving || (!hasArea && !editingId)"
                                    x-text="editingId ? '{{ __('Zonanı yenilə') }}' : '{{ __('Zonanı yadda saxla') }}'"></button>
                            <p class="qzw-muted">{{ __('Sahə şəhərin quru sərhədinə kəsilir və mövcud zonalarla üst-üstə düşən hissə çıxarılır. Saxlandıqdan sonra müştərilər zonalara avtomatik bölünür.') }}</p>
                        </div>
                    </div>
                </template>

                {{-- Zones of the city --}}
                <template x-if="view === 'city'">
                    <div class="qzw-panel">
                        <div style="font-weight:700;margin-bottom:6px">{{ __('Zonalar') }} <span class="qzw-muted" x-text="`(${cityZones().length})`"></span></div>
                        <template x-for="z in cityZones()" :key="z.id">
                            <div class="qzw-row" style="cursor:default" :style="editingId === z.id ? 'background:var(--qzw-soft)' : ''">
                                <span style="display:flex;align-items:center;gap:8px;min-width:0">
                                    <span style="width:12px;height:12px;border-radius:4px;flex:none" :style="`background:${z.color}`"></span>
                                    <span style="min-width:0">
                                        <b x-text="z.name"></b> <span class="qzw-muted" x-text="z.code"></span><br>
                                        <span class="qzw-muted" x-text="`${z.driver_ids.length} {{ __('sürücü') }} · ${z.vehicle_ids.length} {{ __('maşın') }} · ${z.customers} {{ __('müştəri') }}`"></span>
                                    </span>
                                </span>
                                <span style="display:flex;gap:6px;flex:none">
                                    <template x-if="boot.canEdit">
                                        <button type="button" title="{{ __('Redaktə') }}" @click="editZone(z)"><x-filament::icon icon="heroicon-o-pencil-square" style="width:18px;height:18px" /></button>
                                    </template>
                                    <template x-if="boot.canDelete">
                                        <button type="button" title="{{ __('Sil') }}" style="color:#dc2626" @click="deleteZone(z)"><x-filament::icon icon="heroicon-o-trash" style="width:18px;height:18px" /></button>
                                    </template>
                                </span>
                            </div>
                        </template>
                        <p class="qzw-muted" x-show="!cityZones().length">{{ __('Bu ərazidə hələ zona yoxdur.') }}</p>
                    </div>
                </template>
            </div>
        </div>
    </div>
</x-filament-panels::page>
